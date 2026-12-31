<?php
include_once dirname(__FILE__) . '/HAXCMSCron.php';
include_once dirname(__FILE__) . '/AnswerFirst.php';
include_once dirname(__FILE__) . '/ClientErrorMessage.php';
include_once dirname(__FILE__) . '/SiteWriteLock.php';
/**
 * The scheduler (haxtheweb/issues#3581): runs the jobs plugins declare in
 * `schedules` (haxcms-plugins spec/06, Scheduled jobs) and the ones core
 * registers, when they are due. Mirrors haxcms-nodejs src/lib/scheduler.js.
 *
 * Started after a request has been answered (afterRequest), or by system cron
 * through scripts/run-schedules.php. Whoever runs this HAXcms can see the jobs
 * and run one (systemRoutes/v1/schedules.php); nothing a visitor sends can, and
 * a page from the page cache never gets here (bootstrapHAX.php).
 *
 * What is kept, in <systemConfig>/schedules/ (never in a site folder, so a
 * clone, an export or a published copy does not carry it):
 * - due.json   { at, sites }: when there is next something to do. The only file a
 *   check reads. Without it the plan is made again.
 * - state.json { plannedAt, jobs }: for each job when it is next due, when it
 *   last ran and how that went.
 * - changed    there when the plan has to be made again.
 * - run.lock   held by the one run there is at a time.
 *
 * Invariants:
 * - one run at a time for each HAXcms (flock, which the system releases when a
 *   run dies). A run that finds another one leaves;
 * - a job that missed its time, however often, runs once and then waits for
 *   its next time. One seen for the first time waits for its next time too;
 * - a job that fails does not stop the others. It is tried again after 5
 *   minutes, then 15, 45 and so on up to a day, until it works;
 * - a run writes down that it is starting a job before it does, so one that
 *   ends the whole process counts as failed and is not tried at once;
 * - no job starts after the run's time is up; what is left waits for the
 *   next run;
 * - a job in a site holds that site's write lock, so it never collides with
 *   someone saving. A site that is busy is tried again at the next run;
 * - which jobs exist is read at least once an hour, and right after changed()
 *   was called: a plugin was turned on or off, or core has something to do. A
 *   call while a run is going is not lost. In a HAXiam space it is once a day and when a site
 *   came, went or was renamed, so a run does not open every site there is
 *   (HAXCMSSchedulerSpaces.php);
 * - a job of core's that has nothing to do is not there (`when`), so it never
 *   wakes an install or a HAXiam space up;
 * - a visitor never waits for a job. Where the answer can't be finished first,
 *   a visitor's request runs nothing, and a signed-in one starts one job.
 */
class HAXCMSScheduler
{
    const MINUTE_MS = 60000;
    const PLAN_MS = 3600000;
    const PLAN_SPACE_MS = 86400000;
    const RUN_MS = 45000;
    const JOB_MS = 60000;
    const RETRY_MS = 300000;
    const RETRY_MAX_MS = 86400000;
    const LATE_MS = 3600000;
    const SITE_WAIT_SECONDS = 5;
    const ERROR_MAX = 300;

    /**
     * @var array<string, array{cron: string, run: callable, title?: string, when?: callable, file?: string}> jobs core
     * runs itself. `file` is loaded before its functions are called
     */
    public static $coreJobs = array(
        // mail from plugins that did not go out, as long as there is any
        'mail' => array(
            'cron' => '*/5 * * * *',
            'run' => array('HAXCMSMail', 'sendQueued'),
            'when' => array('HAXCMSMail', 'hasQueued'),
            'title' => 'Send email that is waiting',
            'file' => 'HAXCMSMail.php',
        ),
    );
    /** @var callable|null what time it is, in ms (tests) */
    public static $clock = null;

    /**
     * Register a job of core's own. It runs beside the plugins' jobs, for the
     * whole HAXcms.
     * @param callable $run gets the HAXCMS object
     * @param array $more title (what it does, in English) and when (gets the HAXCMS object: whether there is anything
     *   for it to do; without it the job is always there)
     */
    public static function registerJob($id, $cron, $run, array $more = array())
    {
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', (string) $id) !== 1 || HAXCMSCron::next($cron, 0) === null) {
            throw new InvalidArgumentException('a core job needs an id and a cron expression');
        }
        self::$coreJobs[$id] = array('cron' => $cron, 'run' => $run) + $more;
    }

    private static function isWanted($haxcms, $id)
    {
        if (!isset(self::$coreJobs[$id])) {
            return false;
        }
        $job = self::$coreJobs[$id];
        if (isset($job['file'])) {
            require_once dirname(__FILE__) . '/' . $job['file'];
        }
        return !isset($job['when']) || call_user_func($job['when'], $haxcms);
    }

    private static function now()
    {
        return self::$clock !== null ? (int) call_user_func(self::$clock) : (int) floor(microtime(true) * 1000);
    }

    private static function folderOf($haxcms)
    {
        return rtrim((string) $haxcms->configDirectory, '/') . '/schedules';
    }

    private static function readJson($file)
    {
        $value = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        return is_array($value) ? $value : null;
    }

    private static function writeJson($file, array $value)
    {
        $temp = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(4));
        // what a plugin's error says may not be UTF-8
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (@file_put_contents($temp, $json) === false || !@chmod($temp, 0600) || !@rename($temp, $file)) {
            @unlink($temp);
            throw new RuntimeException('the schedule could not be saved');
        }
    }

    /** Whether there may be something to run: one small file is read. */
    public static function isDue($haxcms)
    {
        if (is_file(self::folderOf($haxcms) . '/changed')) {
            return true;
        }
        $due = self::readJson(self::folderOf($haxcms) . '/due.json');
        return !isset($due['at']) || !is_numeric($due['at']) || $due['at'] <= self::now() || self::sitesChanged($haxcms, $due);
    }

    /** When a site last came, went or was renamed in a HAXiam space; null elsewhere, where the hourly plan sees to it. */
    private static function sitesAt($haxcms)
    {
        if (empty($haxcms->config->iam)) {
            return null;
        }
        clearstatcache();
        $at = @filemtime(dirname((string) $haxcms->configDirectory) . '/' . $haxcms->sitesDirectory);
        return $at === false ? 0 : $at;
    }

    private static function sitesChanged($haxcms, array $due)
    {
        return self::sitesAt($haxcms) !== (isset($due['sites']) ? $due['sites'] : null);
    }

    private static function planFor($haxcms)
    {
        return empty($haxcms->config->iam) ? self::PLAN_MS : self::PLAN_SPACE_MS;
    }

    /** Read again which jobs there are at the next check: a plugin was turned on or off, or core has something to do. */
    public static function changed($configDirectory)
    {
        $folder = rtrim((string) $configDirectory, '/') . '/schedules';
        // without the folder nothing was planned yet
        if (is_dir($folder) && @touch("$folder/changed")) {
            @chmod("$folder/changed", 0600);
        }
    }

    /** The settings in config.json, "scheduler": { "automatic": false } leaves everything to cron. */
    public static function isAutomatic($haxcms)
    {
        if (isset($haxcms->config->scheduler->automatic) && is_bool($haxcms->config->scheduler->automatic)) {
            return $haxcms->config->scheduler->automatic;
        }
        // a HAXiam has one space for each person; its instance runs them from cron
        return empty($haxcms->config->iam);
    }

    /** The sites here: [key, name, directory]. A folder that is a site itself is its own HAXcms. */
    private static function sitesOf($haxcms, $root)
    {
        $folder = $root . '/' . $haxcms->sitesDirectory;
        $names = is_dir($folder) ? scandir($folder) : false;
        $out = array();
        foreach (is_array($names) ? $names : array() as $name) {
            // on HAXiam a link is someone else's site, which runs in their space
            if ($name[0] === '.' || !is_dir("$folder/$name") || (!empty($haxcms->config->iam) && is_link("$folder/$name"))) {
                continue;
            }
            $out[] = array('key' => "site/$name", 'name' => $name, 'directory' => "$folder/$name");
        }
        if (count($out) === 0 && is_file("$root/site.json")) {
            $out[] = array('key' => 'site', 'name' => '', 'directory' => $root);
        }
        return $out;
    }

    /** Every job there is now, by key. */
    private static function jobsOf($haxcms)
    {
        require_once dirname(__FILE__) . '/plugins/HAXCMSPluginSystem.php';
        $root = HAXCMSPluginSystem::haxRoot();
        $out = array();
        foreach (self::$coreJobs as $id => $job) {
            if (!self::isWanted($haxcms, $id)) {
                continue;
            }
            $out["core:$id"] = array('scope' => 'core', 'job' => (string) $id, 'cron' => $job['cron']);
        }
        $add = function ($prefix, $site, array $schedules) use (&$out) {
            foreach ($schedules as $s) {
                $out[$prefix . ':' . $s['plugin'] . ':' . $s['id']] = array('scope' => $site ? 'site' : 'system')
                    + ($site ? array('site' => $site['name'], 'siteTitle' => $site['title']) : array())
                    + array('plugin' => $s['plugin'], 'dir' => $s['dir'], 'job' => $s['id'], 'cron' => $s['cron'])
                    + (!empty($s['timeout']) ? array('timeout' => $s['timeout']) : array());
            }
        };
        $schedules = HAXCMSPluginSystem::scheduleReader();
        $add('system', null, $schedules(null));
        foreach (self::sitesOf($haxcms, $root) as $site) {
            $manifest = self::readJson($site['directory'] . '/site.json');
            if (isset($manifest['id']) && is_scalar($manifest['id'])) {
                $site['title'] = isset($manifest['title']) && is_scalar($manifest['title']) && (string) $manifest['title'] !== '' ? (string) $manifest['title'] : $site['name'];
                $add($site['key'], $site, $schedules(array('siteDirectory' => $site['directory'], 'id' => (string) $manifest['id'])));
            }
        }
        return $out;
    }

    private static function failed(array &$job, $now, $error)
    {
        $job['fails'] = (isset($job['fails']) ? $job['fails'] : 0) + 1;
        $job['ok'] = false;
        $job['error'] = mb_substr((string) $error !== '' ? (string) $error : 'failed', 0, self::ERROR_MAX, 'UTF-8');
        $job['next'] = $now + (int) min(self::RETRY_MS * pow(3, min($job['fails'], 10) - 1), self::RETRY_MAX_MS);
    }

    /** Bring the kept jobs in line with the ones there are. */
    private static function plan($haxcms, array &$state, $now)
    {
        $jobs = array();
        foreach (self::jobsOf($haxcms) as $key => $found) {
            $kept = isset($state['jobs'][$key]) && is_array($state['jobs'][$key]) ? $state['jobs'][$key] : array();
            $same = isset($kept['cron'], $kept['next']) && $kept['cron'] === $found['cron'] && is_numeric($kept['next']);
            $next = $same ? (int) $kept['next'] : HAXCMSCron::next($found['cron'], $now);
            if ($next === null) {
                continue;
            }
            $jobs[$key] = $found + array_intersect_key($kept, array_flip(array('last', 'ok', 'ms', 'error', 'fails', 'started'))) + array('next' => $next);
        }
        $state['jobs'] = $jobs;
        $state['plannedAt'] = $now;
    }

    /** Run one job. @return array ran, and busy or error */
    private static function runJob($haxcms, array $job)
    {
        if ($job['scope'] === 'core') {
            if (!self::isWanted($haxcms, $job['job'])) {
                return array('ran' => false);
            }
            call_user_func(self::$coreJobs[$job['job']]['run'], $haxcms);
            return array('ran' => true);
        }
        // a run whose plan is still good has not needed it yet
        require_once dirname(__FILE__) . '/plugins/HAXCMSPluginSystem.php';
        $site = null;
        $lock = null;
        if ($job['scope'] === 'site') {
            $load = function () use ($haxcms, $job) {
                $site = $job['site'] === '' ? $haxcms->loadSiteFromConfig(HAXCMSPluginSystem::haxRoot()) : $haxcms->loadSite($job['site']);
                if (!$site || !isset($site->manifest)) {
                    throw new RuntimeException('the site could not be opened');
                }
                return $site;
            };
            // the lock's name comes from the site; what is changed is read again once it is held
            $lock = SiteWriteLock::acquire($load(), self::SITE_WAIT_SECONDS);
            if ($lock === false) {
                return array('ran' => false, 'busy' => true);
            }
        }
        try {
            if ($job['scope'] === 'site') {
                $site = $load();
                // an engine built earlier in this request may hold older records
                HAXCMSPluginSystem::reset();
            }
            $answer = HAXCMSPluginSystem::runSchedule($site, $job['plugin'], $job['job'], isset($job['last']) ? $job['last'] : null);
            if (!$answer || $answer['status'] === 404 || $answer['status'] === 409) {
                // turned off, or waiting for something it needs
                return array('ran' => false);
            }
            $body = $answer['body'];
            return array('ran' => $body['ran'] === true) + (isset($body['ok']) && $body['ok'] === false ? array('error' => (string) $body['error']) : array());
        } finally {
            SiteWriteLock::release($lock);
        }
    }

    /**
     * Run what is due. Never throws.
     * @param array $opts budget (ms after which no more jobs are started), most (jobs to start at most),
     *   plan (read again which jobs there are), answer (called once this run has the lock), only (run this job
     *   and no other, due or not)
     * @return array ran and failed (job keys), left (how many wait for the next run), busy (another run was
     *   going, or the state could not be kept), unknown (there is no job `only`)
     */
    public static function runDue($haxcms, array $opts = array())
    {
        $result = array('ran' => array(), 'failed' => array(), 'left' => 0, 'busy' => true);
        $folder = self::folderOf($haxcms);
        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
            return $result;
        }
        $lock = @fopen("$folder/run.lock", 'c');
        if ($lock === false) {
            return $result;
        }
        if (!@flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return $result;
        }
        try {
            $result['busy'] = false;
            self::runLocked($haxcms, $folder, $opts, $result);
        } catch (\Throwable $e) {
            error_log('HAXCMS scheduler: ' . $e->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $result;
    }

    private static function runLocked($haxcms, $folder, array $opts, array &$result)
    {
        $budget = isset($opts['budget']) ? $opts['budget'] : self::RUN_MS;
        $most = isset($opts['most']) ? $opts['most'] : PHP_INT_MAX;
        $started = self::now();
        $state = self::readJson("$folder/state.json") ?: array();
        if (!isset($state['jobs']) || !is_array($state['jobs'])) {
            $state['jobs'] = array();
        }
        $due = self::readJson("$folder/due.json");
        $fresh = empty($opts['plan']) && !is_file("$folder/changed") && $due !== null && isset($state['plannedAt'])
            && $started - $state['plannedAt'] < self::planFor($haxcms) && !self::sitesChanged($haxcms, $due);
        // read before the sites are, so one that comes meanwhile is seen next time
        $sites = self::sitesAt($haxcms);
        $dueAt = function ($at) use ($sites) {
            return array('at' => $at) + ($sites === null ? array() : array('sites' => $sites));
        };
        // a run that dies is not started again within the minute
        self::writeJson("$folder/due.json", $dueAt($started + self::MINUTE_MS));
        if (isset($opts['answer'])) {
            call_user_func($opts['answer']);
        }
        foreach ($state['jobs'] as &$job) {
            if (isset($job['started'])) {
                $job['last'] = $job['started'];
                unset($job['started']);
                self::failed($job, $started, 'stopped before it finished');
            }
        }
        unset($job);
        if (!$fresh) {
            // before the jobs are read, so a change that comes meanwhile is seen next time
            @unlink("$folder/changed");
            self::plan($haxcms, $state, $started);
        }
        $only = isset($opts['only']) ? (string) $opts['only'] : null;
        $waiting = $only !== null
            ? (isset($state['jobs'][$only]) ? array($only) : array())
            : array_keys(array_filter($state['jobs'], function ($job) use ($started) {
                return $job['next'] <= $started;
            }));
        if ($only !== null && count($waiting) === 0) {
            $result['unknown'] = true;
        }
        usort($waiting, function ($a, $b) use ($state) {
            return $state['jobs'][$a]['next'] <=> $state['jobs'][$b]['next'];
        });
        $again = 0;
        while (count($waiting) > 0 && $most-- > 0 && self::now() - $started < $budget) {
            $key = array_shift($waiting);
            $job = &$state['jobs'][$key];
            $begun = self::now();
            $job['started'] = $begun;
            self::writeJson("$folder/state.json", $state);
            // time spent waiting on a disk or another server does not count towards this
            @set_time_limit((int) ceil((isset($job['timeout']) ? $job['timeout'] : self::JOB_MS) / 1000));
            try {
                $answer = self::runJob($haxcms, $job);
            } catch (\Throwable $e) {
                $answer = array('ran' => true, 'error' => $e->getMessage());
            }
            @set_time_limit(30);
            unset($job['started']);
            $ended = self::now();
            if (!empty($answer['busy'])) {
                $again++;
            } elseif (isset($answer['error'])) {
                $job['last'] = $begun;
                $job['ms'] = $ended - $begun;
                self::failed($job, $ended, $answer['error']);
                $result['failed'][] = $key;
            } else {
                if ($answer['ran']) {
                    $job['last'] = $begun;
                    $job['ms'] = $ended - $begun;
                    $job['ok'] = true;
                    unset($job['error'], $job['fails']);
                    $result['ran'][] = $key;
                }
                $job['next'] = HAXCMSCron::next($job['cron'], $ended);
                if ($job['scope'] === 'core' && !self::isWanted($haxcms, $job['job'])) {
                    unset($state['jobs'][$key]);
                }
            }
            unset($job);
            self::writeJson("$folder/state.json", $state);
        }
        $result['left'] = count($waiting) + $again;
        self::writeJson("$folder/state.json", $state);
        // at most one run a minute, and a new plan within the hour
        $soonest = min(array_merge(array($state['plannedAt'] + self::planFor($haxcms)), array_values(array_column($state['jobs'], 'next'))));
        self::writeJson("$folder/due.json", $dueAt(max($soonest, $started + self::MINUTE_MS)));
    }

    /**
     * What is known about every job, for whoever runs this HAXcms.
     * @return array jobs, behind (something is over an hour late)
     */
    public static function status($haxcms)
    {
        $state = self::readJson(self::folderOf($haxcms) . '/state.json');
        $jobs = array();
        $behind = false;
        foreach (isset($state['jobs']) && is_array($state['jobs']) ? $state['jobs'] : array() as $key => $job) {
            $jobs[] = array('key' => $key) + $job;
            $behind = $behind || self::now() - $job['next'] > self::LATE_MS;
        }
        return array('jobs' => $jobs, 'behind' => $behind);
    }

    /**
     * The crontab line that runs the jobs here, or '' where there is no cron.
     * Security (SEC-ROUTE): no answer names the server's folders, so whoever
     * adds the line puts theirs in.
     */
    private static function cronLine()
    {
        return DIRECTORY_SEPARATOR === '\\' ? '' : '*/5 * * * * php /path/to/haxcms/system/backend/php/scripts/run-schedules.php';
    }

    /**
     * The jobs as the Scheduled jobs screen shows them. A plan that is out of
     * date is made again first; no job is run.
     * @param string $lang what plugins and their jobs are called in
     */
    public static function describe($haxcms, $lang = 'en')
    {
        $folder = self::folderOf($haxcms);
        $kept = self::readJson("$folder/state.json");
        if (is_file("$folder/changed") || self::readJson("$folder/due.json") === null || !isset($kept['plannedAt']) || self::now() - $kept['plannedAt'] >= self::PLAN_MS) {
            self::runDue($haxcms, array('budget' => 0));
        }
        require_once dirname(__FILE__) . '/plugins/HAXCMSPluginSystem.php';
        $start = self::isAutomatic($haxcms) ? (HAXCMSAnswerFirst::always() ? 'request' : 'signed-in') : 'cron';
        $status = self::status($haxcms);
        $titles = array();
        $jobs = array();
        foreach ($status['jobs'] as $job) {
            $said = array('title' => '', 'jobs' => array());
            if (isset($job['dir'])) {
                if (!isset($titles[$job['dir']])) {
                    $titles[$job['dir']] = HAXCMSPluginSystem::scheduleTitles($job['dir'], $lang);
                }
                $said = $titles[$job['dir']];
            }
            $jobs[] = array(
                'key' => $job['key'],
                'scope' => $job['scope'],
                'site' => isset($job['site']) ? $job['site'] : '',
                'siteTitle' => isset($job['siteTitle']) ? $job['siteTitle'] : '',
                'plugin' => isset($job['plugin']) ? $job['plugin'] : '',
                'pluginTitle' => $said['title'] !== '' ? $said['title'] : (isset($job['plugin']) ? $job['plugin'] : ''),
                'job' => $job['job'],
                'title' => !empty($said['jobs'][$job['job']])
                    ? $said['jobs'][$job['job']]
                    : ($job['scope'] === 'core' && !empty(self::$coreJobs[$job['job']]['title']) ? self::$coreJobs[$job['job']]['title'] : $job['job']),
                'cron' => $job['cron'],
                'next' => $job['next'],
                'last' => isset($job['last']) ? $job['last'] : null,
                'ok' => isset($job['ok']) ? $job['ok'] : null,
                'ms' => isset($job['ms']) ? $job['ms'] : null,
                'error' => isset($job['error']) ? HAXCMSClientErrorMessage::detail($job['error']) : '',
                'fails' => isset($job['fails']) ? $job['fails'] : 0,
            );
        }
        return array(
            // what starts them: any request once it is answered, only one from
            // someone signed in, or only cron
            'start' => $start,
            'behind' => $status['behind'],
            'timeZone' => date_default_timezone_get(),
            'cronLine' => self::cronLine(),
            'jobs' => $jobs,
        );
    }

    /** Check once this request has been answered. Called for every request HAXcms handles itself. */
    public static function watch($haxcms)
    {
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            register_shutdown_function(array(self::class, 'afterRequest'), $haxcms, 0);
        }
    }

    /**
     * After the request: last in line, behind the page cache and mail, which
     * also add themselves while the request is ending.
     */
    public static function afterRequest($haxcms, $turn = 2)
    {
        if ($turn < 2) {
            register_shutdown_function(array(self::class, 'afterRequest'), $haxcms, $turn + 1);
            return;
        }
        $error = error_get_last();
        if ($error !== null && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
            return;
        }
        if (empty($haxcms->configDirectory) || !is_file($haxcms->configDirectory . '/config.php') || !self::isAutomatic($haxcms) || !self::isDue($haxcms)) {
            return;
        }
        if (HAXCMSAnswerFirst::possible()) {
            self::runDue($haxcms, array('answer' => array('HAXCMSAnswerFirst', 'finish')));
        } elseif (!empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_COOKIE['haxcms_refresh_token'])) {
            // the .htaccess HAXcms ships sets the header for everyone, empty for a visitor
            // an editor's request, which can carry a moment more
            self::runDue($haxcms, array('most' => 1, 'budget' => 1000));
        }
    }
}

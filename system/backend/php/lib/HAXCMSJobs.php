<?php
/**
 * Long-running jobs (haxtheweb/issues#3460). The job entity, its states and
 * its routes are specified in
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#jobs-the-job-entity
 * with cases in tests/conformance/entities/jobs.json.
 * Mirrors haxcms-nodejs src/lib/jobs.js.
 *
 * Invariants:
 * - a job is one config document at system scope (jobs/<id>.json), private
 *   to the person who started it: every read checks the owner, and another
 *   person's job is answered exactly like a job that does not exist;
 * - a job id is "job-" and 20 hex characters from random bytes; anything
 *   else is never looked up, so an id can never be a path;
 * - every change to a job, and every decision that reads more than one job
 *   (the per-owner limit, which queued job goes next), runs inside the
 *   system write lock, so two requests never both take the last slot;
 * - a finished job (done, failed, cancelled) never changes again;
 * - what a runner throws reaches the client only when it is a
 *   HAXCMSJobError, a message written for people; anything else is logged
 *   and the client gets a general message, so no path or stack trace leaves
 *   the server;
 * - under PHP-FPM a job runs after the answer has been sent
 *   (fastcgi_finish_request, then runDeferred from the system API router);
 *   without FPM it runs inside the request that started it.
 */
include_once dirname(__FILE__) . '/EntityRegistry.php';
include_once dirname(__FILE__) . '/HAXCMSApiMessageCodes.php';
include_once dirname(__FILE__) . '/ConfigStorage.php';
include_once dirname(__FILE__) . '/SiteWriteLock.php';

/** A refusal with a code (unknown-kind, not-found, job-finished...). */
class HAXCMSJobsException extends RuntimeException
{
    public $errorCode;
    public $status;
    private static $statuses = array(
        'not-found' => 404,
        'job-finished' => 409,
        'unknown-kind' => 400,
        'owner-required' => 401,
        'unknown-step' => 400,
    );

    public function __construct($errorCode, $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
        $this->errorCode = $errorCode;
        $this->status = isset(self::$statuses[$errorCode]) ? self::$statuses[$errorCode] : 400;
    }
}

/** Thrown by a runner to fail its job with a message meant for people. */
class HAXCMSJobError extends RuntimeException
{
}

// thrown by the context's step() when the job was cancelled or ran out of
// time; the record is already finished, so run() leaves it as it is
class HAXCMSJobStopped extends RuntimeException
{
}

/** What a runner gets: the job id, its input, who started it and step(). */
class HAXCMSJobContext
{
    public $id;
    public $input;
    // who started the job: what it does, it does as them
    public $owner;
    private $jobs;

    public function __construct($jobs, $id, $input, $owner = '')
    {
        $this->jobs = $jobs;
        $this->id = $id;
        $this->input = $input;
        $this->owner = is_string($owner) ? $owner : '';
    }

    /** Report a step, with optional progress array('done' => n, 'total' => n|null). */
    public function step($name, $progress = null)
    {
        $this->jobs->step($this->id, $name, $progress);
    }
}

class HAXCMSJobs
{
    const WORKING_PER_OWNER = 2;
    const STALL_SECONDS = 300;
    const DEFAULT_TIME_LIMIT_SECONDS = 1800;
    const RETAIN_SECONDS = 86400;
    const GENERAL_ERROR = 'The job stopped because of an error.';
    // the error codes a job fails with when nothing the runner said applies
    const STALLED = 'stalled';
    const TIME_LIMIT = 'time-limit';
    const ID = '/^job-[0-9a-f]{20}$/';

    private static $kinds = array();
    // ids to run after the answer, with the jobs they belong to
    private static $deferred = array();

    private $storage;
    private $systemDirectory;
    private $now;
    private $log;

    public static function limits()
    {
        return array(
            'workingPerOwner' => self::WORKING_PER_OWNER,
            'stallSeconds' => self::STALL_SECONDS,
            'defaultTimeLimitSeconds' => self::DEFAULT_TIME_LIMIT_SECONDS,
            'retainSeconds' => self::RETAIN_SECONDS,
        );
    }

    /**
     * Register a kind of job.
     * @param string $kind machine name
     * @param array $spec array('steps' => [names], 'timeLimitSeconds' => int, 'run' => callable($input, HAXCMSJobContext) returning the result array, 'cleanup' => callable($job))
     */
    public static function registerKind($kind, $spec)
    {
        $kind = (string) $kind;
        if (!preg_match(ConfigStorage::MACHINE_NAME, $kind) || strlen($kind) > 64) {
            throw new InvalidArgumentException('"' . $kind . '" is not a job kind machine name');
        }
        if (!is_array($spec) || !isset($spec['run']) || !is_callable($spec['run'])) {
            throw new InvalidArgumentException('job kind "' . $kind . '" needs a run function');
        }
        $limit = isset($spec['timeLimitSeconds']) && is_int($spec['timeLimitSeconds'])
            ? min(max($spec['timeLimitSeconds'], 1), 86400)
            : self::DEFAULT_TIME_LIMIT_SECONDS;
        self::$kinds[$kind] = array(
            'steps' => isset($spec['steps']) && is_array($spec['steps']) ? array_values(array_map('strval', $spec['steps'])) : array(),
            'timeLimitSeconds' => $limit,
            'run' => $spec['run'],
            'cleanup' => isset($spec['cleanup']) && is_callable($spec['cleanup']) ? $spec['cleanup'] : null,
        );
    }

    public static function unregisterKind($kind)
    {
        unset(self::$kinds[(string) $kind]);
    }

    /**
     * @param array $options array('systemDirectory' => ..., 'now' => callable returning ms, 'log' => callable($message))
     */
    public function __construct($options = array())
    {
        $this->systemDirectory = isset($options['systemDirectory']) ? $options['systemDirectory'] : '';
        $this->now = isset($options['now']) && is_callable($options['now'])
            ? $options['now']
            : function () {
                return (int) floor(microtime(true) * 1000);
            };
        $this->log = isset($options['log']) && is_callable($options['log'])
            ? $options['log']
            : function ($message) {
                error_log($message);
            };
        $registry = new EntityRegistry();
        $this->storage = new ConfigStorage(
            $registry->getDefinition('job'),
            array('systemDirectory' => $this->systemDirectory)
        );
    }

    /** The jobs of a running HAXcms (its system config folder). */
    public static function forHAXCMS($haxcms)
    {
        return new HAXCMSJobs(array('systemDirectory' => $haxcms->configDirectory));
    }

    // ---- time ----

    private function nowMs()
    {
        return (int) call_user_func($this->now);
    }

    /** Milliseconds as 2026-12-08T22:00:00.000Z, the form Node's toISOString writes. */
    public static function iso($ms)
    {
        $ms = (int) $ms;
        $seconds = intdiv($ms, 1000);
        $rest = $ms - $seconds * 1000;
        if ($rest < 0) {
            $seconds -= 1;
            $rest += 1000;
        }
        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $rest);
    }

    /** An ISO time as milliseconds, or null. */
    public static function ms($value)
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,3}))?Z$/', $value, $m) !== 1) {
            return null;
        }
        $date = DateTime::createFromFormat('Y-m-d\TH:i:s', $m[1], new DateTimeZone('UTC'));
        if (!$date) {
            return null;
        }
        $fraction = isset($m[2]) ? (int) str_pad($m[2], 3, '0') : 0;
        return $date->getTimestamp() * 1000 + $fraction;
    }

    // ---- records ----

    private function lockedRun($work)
    {
        return SiteWriteLock::systemTransaction($work, array('systemDirectory' => $this->systemDirectory));
    }

    private function read($id)
    {
        return is_string($id) && preg_match(self::ID, $id) === 1 ? $this->storage->read($id) : null;
    }

    // inside the lock: the outer lock is held, so write() does not take it again
    private function store($id, $record)
    {
        $this->storage->write($id, $record);
    }

    private function ids()
    {
        return array_values(array_filter($this->storage->storedKeys(), function ($id) {
            return preg_match(HAXCMSJobs::ID, $id) === 1;
        }));
    }

    private static function isFinished($record)
    {
        return in_array($record['state'], array('done', 'failed', 'cancelled'), true);
    }

    private function finish($record, $state, $fields = array())
    {
        return array_merge($record, $fields, array(
            'state' => $state,
            'finishedAt' => self::iso($this->nowMs()),
        ));
    }

    /** The job as a client sees it: no owner, input or heartbeat. */
    public static function view($id, $record)
    {
        // what the error is in every language: the shared code of its message
        $found = isset($record['error']) ? HAXCMSApiMessageCodes::match($record['error']) : null;
        return array(
            'id' => $id,
            'kind' => $record['kind'],
            'state' => $record['state'],
            'steps' => isset($record['steps']) && is_array($record['steps']) ? $record['steps'] : array(),
            'step' => isset($record['step']) ? $record['step'] : null,
            'progress' => isset($record['progress']) ? $record['progress'] : null,
            'result' => isset($record['result']) ? $record['result'] : null,
            'error' => isset($record['error']) ? $record['error'] : null,
        ) + ($found ? array('errorCode' => $found['code'], 'errorParams' => (object) $found['params']) : array()) + array(
            'cancelRequested' => isset($record['cancelRequested']) && $record['cancelRequested'] === true,
            'createdAt' => $record['createdAt'],
            'startedAt' => isset($record['startedAt']) ? $record['startedAt'] : null,
            'finishedAt' => isset($record['finishedAt']) ? $record['finishedAt'] : null,
        );
    }

    private function limitOf($record)
    {
        return isset($record['timeLimitSeconds']) && is_int($record['timeLimitSeconds'])
            ? $record['timeLimitSeconds']
            : self::DEFAULT_TIME_LIMIT_SECONDS;
    }

    // a working job whose process went away, or ran past its limit, is
    // failed; returns the record as it should now be stored
    private function settled($record)
    {
        if (!is_array($record) || $record['state'] !== 'working') {
            return $record;
        }
        $at = $this->nowMs();
        $last = self::ms(isset($record['heartbeatAt']) && $record['heartbeatAt'] ? $record['heartbeatAt'] : $record['startedAt']);
        if ($last !== null && $at - $last > self::STALL_SECONDS * 1000) {
            return $this->finish($record, 'failed', array('error' => self::STALLED));
        }
        $started = self::ms($record['startedAt']);
        if ($started !== null && $at - $started > $this->limitOf($record) * 1000) {
            return $this->finish($record, 'failed', array('error' => self::TIME_LIMIT));
        }
        return $record;
    }

    // inside the lock: settle every working job of this owner, then move the
    // oldest queued jobs into free slots; returns the ids moved to working
    private function promote($owner)
    {
        $mine = array();
        foreach ($this->ids() as $id) {
            $record = $this->read($id);
            if (!is_array($record) || !isset($record['owner']) || $record['owner'] !== $owner) {
                continue;
            }
            $next = $this->settled($record);
            if ($next !== $record) {
                $this->store($id, $next);
                $record = $next;
            }
            $mine[] = array('id' => $id, 'record' => $record);
        }
        $working = 0;
        $queued = array();
        foreach ($mine as $job) {
            if ($job['record']['state'] === 'working') {
                $working++;
            } elseif ($job['record']['state'] === 'queued') {
                $queued[] = $job;
            }
        }
        usort($queued, function ($a, $b) {
            $diff = HAXCMSJobs::ms($a['record']['createdAt']) - HAXCMSJobs::ms($b['record']['createdAt']);
            if ($diff !== 0) {
                return $diff < 0 ? -1 : 1;
            }
            return strcmp($a['id'], $b['id']);
        });
        $started = array();
        foreach ($queued as $job) {
            if ($working >= self::WORKING_PER_OWNER) {
                break;
            }
            $this->store($job['id'], array_merge($job['record'], array(
                'state' => 'working',
                'startedAt' => self::iso($this->nowMs()),
            )));
            $started[] = $job['id'];
            $working++;
        }
        return $started;
    }

    // inside the lock: remove jobs finished more than RETAIN_SECONDS ago
    private function sweep()
    {
        $at = $this->nowMs();
        foreach ($this->ids() as $id) {
            $record = $this->read($id);
            if (!is_array($record) || !self::isFinished($record)) {
                continue;
            }
            $finished = self::ms(isset($record['finishedAt']) ? $record['finishedAt'] : null);
            if ($finished === null || $at - $finished <= self::RETAIN_SECONDS * 1000) {
                continue;
            }
            $kind = isset(self::$kinds[$record['kind']]) ? self::$kinds[$record['kind']] : null;
            if ($kind && $kind['cleanup']) {
                try {
                    call_user_func($kind['cleanup'], self::view($id, $record));
                } catch (Throwable $e) {
                    call_user_func($this->log, 'jobs: cleanup of ' . $id . ' failed: ' . $e->getMessage());
                }
            }
            $this->storage->remove($id);
        }
    }

    private function owned($id, $owner)
    {
        $record = $this->read($id);
        if (!is_array($record) || !is_string($owner) || $owner === '' || !isset($record['owner']) || $record['owner'] !== $owner) {
            throw new HAXCMSJobsException('not-found', 'No such job');
        }
        return $record;
    }

    // ---- operations ----

    /**
     * Start a job: working when the owner has a free slot, otherwise queued.
     * Nothing runs yet; pass the ids in 'next' to runLater().
     * @return array array('job' => ..., 'next' => [ids])
     */
    public function start($kindName, $input, $owner)
    {
        $kindName = (string) $kindName;
        if (!isset(self::$kinds[$kindName])) {
            throw new HAXCMSJobsException('unknown-kind', '"' . $kindName . '" is not a job kind');
        }
        if (!is_string($owner) || $owner === '') {
            throw new HAXCMSJobsException('owner-required', 'A job needs a signed-in owner');
        }
        $kind = self::$kinds[$kindName];
        return $this->lockedRun(function () use ($kindName, $kind, $input, $owner) {
            $this->sweep();
            $id = 'job-' . bin2hex(random_bytes(10));
            $at = self::iso($this->nowMs());
            $this->store($id, array(
                'kind' => $kindName,
                'owner' => $owner,
                'state' => 'queued',
                'steps' => $kind['steps'],
                'step' => null,
                'progress' => null,
                'input' => (is_array($input) && count($input) > 0 && array_keys($input) !== range(0, count($input) - 1)) || $input instanceof stdClass
                    ? $input
                    : new stdClass(),
                'result' => null,
                'error' => null,
                'cancelRequested' => false,
                'timeLimitSeconds' => $kind['timeLimitSeconds'],
                'createdAt' => $at,
                'startedAt' => null,
                'heartbeatAt' => null,
                'finishedAt' => null,
            ));
            $next = $this->promote($owner);
            return array('job' => self::view($id, $this->read($id)), 'next' => $next);
        });
    }

    /**
     * Report a step of a working job (what the context's step() does).
     * Throws HAXCMSJobStopped when the job was cancelled or is past its time
     * limit, and unknown-step for a step its kind does not declare.
     */
    public function step($id, $name, $progress = null)
    {
        $stopped = $this->lockedRun(function () use ($id, $name, $progress) {
            $record = $this->read($id);
            if (!is_array($record) || $record['state'] !== 'working') {
                return true;
            }
            if (isset($record['cancelRequested']) && $record['cancelRequested'] === true) {
                $this->store($id, $this->finish($record, 'cancelled'));
                return true;
            }
            $started = self::ms($record['startedAt']);
            if ($started !== null && $this->nowMs() - $started > $this->limitOf($record) * 1000) {
                $this->store($id, $this->finish($record, 'failed', array('error' => self::TIME_LIMIT)));
                return true;
            }
            $steps = isset($record['steps']) && is_array($record['steps']) ? $record['steps'] : array();
            if (!in_array((string) $name, $steps, true)) {
                throw new HAXCMSJobsException('unknown-step', '"' . $name . '" is not a step of this job');
            }
            $shaped = null;
            if (is_array($progress)) {
                $done = isset($progress['done']) && is_int($progress['done']) && $progress['done'] >= 0 ? $progress['done'] : 0;
                $total = isset($progress['total']) && is_int($progress['total']) && $progress['total'] >= 1 ? $progress['total'] : null;
                $shaped = array('done' => $done, 'total' => $total);
            }
            $this->store($id, array_merge($record, array(
                'step' => (string) $name,
                'progress' => $shaped,
                'heartbeatAt' => self::iso($this->nowMs()),
            )));
            return false;
        });
        if ($stopped) {
            throw new HAXCMSJobStopped('job stopped');
        }
    }

    /**
     * Run a working job's runner to the end in this process.
     * @return array array('job' => ..., 'next' => [ids of queued jobs that took the freed slot])
     */
    public function run($id)
    {
        $record = $this->read($id);
        if (!is_array($record) || $record['state'] !== 'working') {
            return array('job' => is_array($record) ? self::view($id, $record) : null, 'next' => array());
        }
        $kind = isset(self::$kinds[$record['kind']]) ? self::$kinds[$record['kind']] : null;
        $input = isset($record['input']) ? $record['input'] : new stdClass();
        $outcome = null;
        try {
            if (!$kind) {
                throw new RuntimeException('job kind "' . $record['kind'] . '" is not registered');
            }
            $result = call_user_func($kind['run'], $input, new HAXCMSJobContext($this, $id, $input, isset($record['owner']) ? $record['owner'] : ''));
            $outcome = array(
                'state' => 'done',
                'result' => is_array($result) && count($result) > 0 && array_keys($result) !== range(0, count($result) - 1)
                    ? $result
                    : ($result instanceof stdClass ? $result : new stdClass()),
            );
        } catch (HAXCMSJobStopped $e) {
            $outcome = null;
        } catch (HAXCMSJobError $e) {
            $message = $e->getMessage() !== '' ? $e->getMessage() : self::GENERAL_ERROR;
            $outcome = array('state' => 'failed', 'error' => mb_substr($message, 0, 500));
        } catch (Throwable $e) {
            call_user_func($this->log, 'jobs: ' . $id . ' (' . $record['kind'] . ') failed: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            $outcome = array('state' => 'failed', 'error' => self::GENERAL_ERROR);
        }
        $owner = $record['owner'];
        return $this->lockedRun(function () use ($id, $outcome, $owner) {
            $current = $this->read($id);
            if (is_array($current) && !self::isFinished($current) && $outcome !== null) {
                $fields = $outcome['state'] === 'done'
                    ? array('result' => $outcome['result'], 'error' => null)
                    : array('result' => null, 'error' => $outcome['error']);
                $current = $this->finish($current, $outcome['state'], $fields);
                $this->store($id, $current);
            }
            $next = $this->promote($owner);
            return array('job' => is_array($current) ? self::view($id, $current) : null, 'next' => $next);
        });
    }

    /** One of the owner's jobs, settled. @return array array('job' => ..., 'next' => [ids]) */
    public function get($id, $owner)
    {
        $this->owned($id, $owner);
        return $this->lockedRun(function () use ($id, $owner) {
            $record = $this->owned($id, $owner);
            $next = $this->settled($record);
            $started = array();
            if ($next !== $record) {
                $this->store($id, $next);
                $started = $this->promote($owner);
            }
            return array('job' => self::view($id, $next), 'next' => $started);
        });
    }

    /** The owner's jobs, newest first, settled. @return array array('jobs' => [...], 'next' => [ids]) */
    public function listJobs($owner)
    {
        if (!is_string($owner) || $owner === '') {
            return array('jobs' => array(), 'next' => array());
        }
        return $this->lockedRun(function () use ($owner) {
            $this->sweep();
            $next = $this->promote($owner);
            $mine = array();
            foreach ($this->ids() as $id) {
                $record = $this->read($id);
                if (is_array($record) && isset($record['owner']) && $record['owner'] === $owner) {
                    $mine[] = array('id' => $id, 'record' => $record);
                }
            }
            usort($mine, function ($a, $b) {
                $diff = HAXCMSJobs::ms($b['record']['createdAt']) - HAXCMSJobs::ms($a['record']['createdAt']);
                if ($diff !== 0) {
                    return $diff < 0 ? -1 : 1;
                }
                return strcmp($b['id'], $a['id']);
            });
            $jobs = array();
            foreach ($mine as $job) {
                $jobs[] = self::view($job['id'], $job['record']);
            }
            return array('jobs' => $jobs, 'next' => $next);
        });
    }

    /** Cancel one of the owner's jobs. @return array array('job' => ...) */
    public function cancel($id, $owner)
    {
        $this->owned($id, $owner);
        return $this->lockedRun(function () use ($id, $owner) {
            $record = $this->settled($this->owned($id, $owner));
            if (self::isFinished($record)) {
                throw new HAXCMSJobsException('job-finished', 'This job has already finished');
            }
            $next = $record['state'] === 'queued'
                ? $this->finish($record, 'cancelled')
                : array_merge($record, array('cancelRequested' => true));
            $this->store($id, $next);
            return array('job' => self::view($id, $next));
        });
    }

    /** The stored record (tests). */
    public function readRecord($id)
    {
        return $this->read($id);
    }

    // ---- running after the answer ----

    /**
     * Run jobs once this request has been answered. Under PHP-FPM they wait
     * for runDeferred(), which the system API router calls after the route;
     * without fastcgi_finish_request they run now, inside this request.
     */
    public static function runLater($jobs, $ids)
    {
        if (!is_array($ids) || count($ids) === 0) {
            return;
        }
        if (function_exists('fastcgi_finish_request')) {
            foreach ($ids as $id) {
                self::$deferred[] = array($jobs, $id);
            }
            return;
        }
        self::runNow($jobs, $ids);
    }

    private static function runNow($jobs, $ids)
    {
        $queue = array_values($ids);
        while (count($queue) > 0) {
            $id = array_shift($queue);
            $record = $jobs->readRecord($id);
            if (is_array($record)) {
                @set_time_limit($jobs->limitOf($record) + 60);
            }
            try {
                $ran = $jobs->run($id);
                foreach ($ran['next'] as $next) {
                    $queue[] = $next;
                }
            } catch (Throwable $e) {
                error_log('jobs: ' . $id . ' could not run: ' . $e->getMessage());
            }
        }
    }

    /**
     * Called by the system API router after the route has answered: send the
     * answer to the client, then run the deferred jobs in this process.
     */
    public static function runDeferred()
    {
        if (count(self::$deferred) === 0) {
            return;
        }
        $deferred = self::$deferred;
        self::$deferred = array();
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        ignore_user_abort(true);
        foreach ($deferred as $pair) {
            self::runNow($pair[0], array($pair[1]));
        }
    }

    /**
     * What a route that does long work calls: start the job and, when it got
     * a slot, run it after the answer (or now, without FPM).
     * @return array the job as the client sees it
     */
    public static function startJob($haxcms, $kind, $input, $owner)
    {
        $jobs = self::forHAXCMS($haxcms);
        $started = $jobs->start($kind, $input, $owner);
        self::runLater($jobs, $started['next']);
        if (!function_exists('fastcgi_finish_request') && count($started['next']) > 0) {
            // it ran inside this request: answer with how it ended
            $after = $jobs->readRecord($started['job']['id']);
            return is_array($after) ? self::view($started['job']['id'], $after) : $started['job'];
        }
        return $started['job'];
    }
}

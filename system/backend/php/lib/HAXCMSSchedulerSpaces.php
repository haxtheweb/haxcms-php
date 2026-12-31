<?php
include_once dirname(__FILE__) . '/HAXCMSScheduler.php';
include_once dirname(__FILE__) . '/IamTenant.php';
/**
 * The scheduled jobs of a whole HAXiam (haxtheweb/issues#3581): every person
 * there has a HAXcms of their own (users/<name>), and system cron starts one
 * run for all of them through scripts/run-schedules.php.
 *
 * Invariants:
 * - one run at a time for the instance (flock on <users>/.schedules.lock);
 * - a space with nothing due costs one small file and one folder's time. Only
 *   one with something due is opened, in a process of its own, because a
 *   process belongs to one space (HAXCMS_ROOT);
 * - the space that has waited longest goes first. Each gets 45 seconds to
 *   start jobs in and no space starts once the run's time is up, so one with
 *   a lot to do does not hold up the rest for long;
 * - a space that goes wrong does not stop the others;
 * - someone else's site that is shared into a space runs in its owner's space.
 */
class HAXCMSSchedulerSpaces
{
    const RUN_MS = 600000;
    // a space's own time, and the longest a job may ask for
    const SPACE_SECONDS = 645;

    /** The folder with everyone's space when this core serves a HAXiam, or ''. */
    public static function usersDirectory($core)
    {
        $users = dirname($core, 2) . '/users';
        return is_file("$core/_config/IAM") && is_dir($users) ? $users : '';
    }

    /** The spaces with something due, the longest waiting first. */
    public static function due($users)
    {
        $due = array();
        foreach (scandir($users) ?: array() as $name) {
            $config = "$users/$name/_config";
            if (!IamTenant::isValidName($name) || is_link("$users/$name") || !is_file("$config/config.php")) {
                continue;
            }
            $space = (object) array('configDirectory' => $config, 'sitesDirectory' => '_sites', 'config' => (object) array('iam' => true));
            if (HAXCMSScheduler::isDue($space)) {
                $file = is_file("$config/schedules/due.json") ? json_decode((string) @file_get_contents("$config/schedules/due.json"), true) : null;
                $due[$name] = isset($file['at']) && is_numeric($file['at']) ? $file['at'] : 0;
            }
        }
        asort($due);
        return array_map('strval', array_keys($due));
    }

    /**
     * Run what is due in every space.
     * @param callable $run gets a space's name; gives what HAXCMSScheduler::runDue did there, or null when it went wrong
     * @param int $budget ms after which no more spaces are started
     * @return array ran and failed (<space>/<job key>), broken (spaces that went wrong), left (how many spaces wait
     *   for the next run), busy (another run was going)
     */
    public static function runAll($users, $run, $budget = self::RUN_MS)
    {
        $result = array('ran' => array(), 'failed' => array(), 'broken' => array(), 'left' => 0, 'busy' => true);
        $lock = @fopen("$users/.schedules.lock", 'c');
        if ($lock === false) {
            error_log('HAXCMS scheduler: ' . $users . ' is not writable');
            return $result;
        }
        if (!@flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return $result;
        }
        $result['busy'] = false;
        $started = microtime(true);
        $waiting = self::due($users);
        while (count($waiting) > 0 && (microtime(true) - $started) * 1000 < $budget) {
            $name = array_shift($waiting);
            $answer = call_user_func($run, $name);
            if (!is_array($answer)) {
                $result['broken'][] = $name;
                continue;
            }
            foreach (array('ran', 'failed') as $how) {
                foreach (isset($answer[$how]) && is_array($answer[$how]) ? $answer[$how] : array() as $key) {
                    $result[$how][] = "$name/$key";
                }
            }
        }
        $result['left'] = count($waiting);
        flock($lock, LOCK_UN);
        fclose($lock);
        return $result;
    }

    /** Run one space in a process of its own. Null when it did not finish. */
    public static function runSpace($script, $name)
    {
        $process = proc_open(
            array(PHP_BINARY, $script, '--iamUser=' . $name, '--json'),
            array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => STDERR),
            $pipes
        );
        if (!is_resource($process)) {
            return null;
        }
        stream_set_blocking($pipes[1], false);
        $said = '';
        $until = time() + self::SPACE_SECONDS;
        while (!feof($pipes[1]) && time() < $until) {
            $read = array($pipes[1]);
            $none = null;
            if (stream_select($read, $none, $none, 1) > 0) {
                $said .= (string) fread($pipes[1], 65536);
            }
        }
        if (!feof($pipes[1])) {
            // the job it was on counts as failed at its next run
            proc_terminate($process, 9);
        }
        fclose($pipes[1]);
        proc_close($process);
        $lines = explode("\n", trim($said));
        $answer = json_decode(end($lines), true);
        return is_array($answer) ? $answer : null;
    }
}

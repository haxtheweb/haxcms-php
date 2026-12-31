<?php
/**
 * When a scheduled job is due (haxtheweb/issues#3581): the five-field cron
 * expressions plugins write in `schedules` (haxcms-plugins spec/06, Scheduled
 * jobs), read in the server's own time zone.
 * Mirrors haxcms-nodejs src/lib/cron.js; both are held to
 * tests/fixtures/scheduler/cron-vectors.json.
 *
 * Rules:
 * - minute, hour, day of month, month, day of week; each a *, a number, a
 *   range, a step (*\/15, 8-18/2) or a list of those. Months and days may be
 *   names (jan, mon), and Sunday is 0 or 7;
 * - when both day fields are limited, a day that matches either one counts,
 *   as in every cron;
 * - clock changes: a time the clock skips runs right after the jump, and a
 *   time it repeats runs once. A job for every hour keeps going through both.
 *
 * Times are milliseconds since 1970, as in haxcms-nodejs.
 */
class HAXCMSCron
{
    const FIELDS = array(
        array(0, 59, array()),
        array(0, 23, array()),
        array(1, 31, array()),
        array(1, 12, array('jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec')),
        array(0, 7, array('sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat')),
    );
    // Feb 29 comes back within 8 years, also across a century
    const MAX_DAYS = 2929;

    private static function numberIn($text, array $field)
    {
        $name = array_search(strtolower($text), $field[2], true);
        if ($name !== false) {
            return $name + $field[0];
        }
        if (preg_match('/^\d{1,2}$/D', $text) !== 1) {
            return null;
        }
        $n = (int) $text;
        return $n >= $field[0] && $n <= $field[1] ? $n : null;
    }

    /** @return array<int, bool>|null the values a field names, as keys */
    private static function valuesOf($text, array $field)
    {
        $out = array();
        foreach (explode(',', $text) as $part) {
            $pieces = explode('/', $part);
            $step = isset($pieces[1]) ? $pieces[1] : null;
            if (count($pieces) > 2 || ($step !== null && preg_match('/^[1-9]\d?$/D', $step) !== 1)) {
                return null;
            }
            $from = $field[0];
            $to = $field[1];
            if ($pieces[0] !== '*') {
                $ends = explode('-', $pieces[0]);
                $from = self::numberIn($ends[0], $field);
                $to = count($ends) > 1 ? self::numberIn($ends[1], $field) : $from;
                if (count($ends) > 2 || $from === null || $to === null || $from > $to) {
                    return null;
                }
                if (count($ends) === 1 && $step !== null) {
                    $to = $field[1];
                }
            }
            for ($n = $from; $n <= $to; $n += $step === null ? 1 : (int) $step) {
                $out[$n] = true;
            }
        }
        return $out;
    }

    /** The expression's fields, or null when it is not one. */
    public static function parse($expression)
    {
        $parts = is_string($expression) ? preg_split('/\s+/', trim($expression)) : array();
        if (!is_array($parts) || count($parts) !== 5) {
            return null;
        }
        $sets = array();
        foreach ($parts as $i => $part) {
            $set = self::valuesOf($part, self::FIELDS[$i]);
            if ($set === null) {
                return null;
            }
            $sets[] = $set;
        }
        if (isset($sets[4][7])) {
            unset($sets[4][7]);
            $sets[4][0] = true;
        }
        return array(
            'minutes' => $sets[0],
            'hours' => $sets[1],
            'days' => $sets[2],
            'months' => $sets[3],
            'weekdays' => $sets[4],
            'anyDay' => $parts[2][0] === '*' || $parts[4][0] === '*',
        );
    }

    private static function dayMatches(array $cron, $month, $day, $weekday)
    {
        if (!isset($cron['months'][$month])) {
            return false;
        }
        $a = isset($cron['days'][$day]);
        $b = isset($cron['weekdays'][$weekday]);
        return $cron['anyDay'] ? $a && $b : $a || $b;
    }

    /**
     * The first time after $after (ms) that the expression names, or null
     * when it is not an expression or never comes (Feb 30).
     * @return int|null
     */
    public static function next($expression, $after)
    {
        $cron = self::parse($expression);
        if ($cron === null) {
            return null;
        }
        if (count($cron['hours']) === 24) {
            // every hour: walk real minutes, so a clock change never leaves a gap
            $first = (intdiv((int) $after, 60000) + 1) * 60;
            for ($i = 0; $i < 1440; $i++) {
                $at = $first + $i * 60;
                list($minute, $month, $day, $weekday) = array_map('intval', explode(' ', date('i n j w', $at)));
                if (isset($cron['minutes'][$minute]) && self::dayMatches($cron, $month, $day, $weekday)) {
                    return $at * 1000;
                }
            }
        }
        list($year, $month, $day) = array_map('intval', explode(' ', date('Y n j', intdiv((int) $after, 1000))));
        for ($i = 0; $i < self::MAX_DAYS; $i++) {
            // the calendar day, without a clock in it
            $noon = (int) gmmktime(12, 0, 0, $month, $day + $i, $year);
            list($y, $m, $d, $w) = array_map('intval', explode(' ', gmdate('Y n j w', $noon)));
            if (!self::dayMatches($cron, $m, $d, $w)) {
                continue;
            }
            $best = null;
            foreach (array_keys($cron['hours']) as $hour) {
                foreach (array_keys($cron['minutes']) as $minute) {
                    $at = (new DateTime(sprintf('%04d-%02d-%02d %02d:%02d:00', $y, $m, $d, $hour, $minute)))->getTimestamp() * 1000;
                    if ($at > $after && ($best === null || $at < $best)) {
                        $best = $at;
                    }
                }
            }
            if ($best !== null) {
                return $best;
            }
        }
        return null;
    }
}

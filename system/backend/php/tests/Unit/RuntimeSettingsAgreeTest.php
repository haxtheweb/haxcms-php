<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The APCu size HAXcms ships is written in four places: the Docker image, the
 * DDEV project, the PHP-FPM tuning script and the read-only check of a server.
 * A server tuned with one number and checked against another would look wrong
 * (or right) when it is not, so the four must name the same size.
 */
final class RuntimeSettingsAgreeTest extends TestCase
{
    public function testEveryPlaceThatSetsTheApcuSizeNamesTheSameSize(): void
    {
        $root = dirname(__DIR__, 5);
        $places = array(
            'scripts/docker/apcu.ini' => '/^apc\.shm_size=(\d+)M$/m',
            '.ddev/php/zz-haxcms-apcu.ini' => '/^apc\.shm_size=(\d+)M$/m',
            'scripts/haxcms-tune.sh' => '/^raise apc\.shm_size (\d+)M /m',
            'scripts/perf-check.sh' => '/ini apc\.shm_size\).*"(\d+)M or more" "\$\(atleast "\$v" \1\)"/',
        );
        $sizes = array();
        foreach ($places as $file => $pattern) {
            $this->assertSame(1, preg_match($pattern, (string) file_get_contents($root . '/' . $file), $match), "$file names no APCu size");
            $sizes[$file] = $match[1];
        }
        $this->assertCount(1, array_unique($sizes), 'APCu sizes differ: ' . json_encode($sizes));
    }
}

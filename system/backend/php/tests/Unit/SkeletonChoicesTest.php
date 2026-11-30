<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

include_once dirname(__DIR__, 2) . '/lib/SkeletonChoices.php';

/**
 * Kit answers (haxtheweb/issues#3434): SkeletonChoices::apply against
 * tests/fixtures/skeleton-choices-cases.json. haxcms-nodejs runs the same
 * file (test/fixtures/skeleton-choices-cases.json, kept identical) through
 * applySkeletonChoices, so the two backends answer every case the same.
 */
class SkeletonChoicesTest extends TestCase
{
    public static function cases(): array
    {
        $doc = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/skeleton-choices-cases.json'), true);
        $out = array();
        foreach ($doc['cases'] as $case) {
            $out[$case['name']] = array($case);
        }
        return $out;
    }

    #[DataProvider('cases')]
    public function testCase(array $case): void
    {
        $before = json_encode($case['skeleton']);
        $answers = array_key_exists('answers', $case) ? $case['answers'] : null;
        $result = SkeletonChoices::apply($case['skeleton'], $answers, $case['installedThemes']);
        $this->assertSame($case['expect'], $result);
        // the trusted skeleton is never modified
        $this->assertSame($before, json_encode($case['skeleton']));
    }

    public function testFixtureIsTheSameAsHaxcmsNodejs(): void
    {
        $doc = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/skeleton-choices-cases.json'), true);
        $this->assertStringContainsString('keep the two copies identical', $doc['$comment']);
        $this->assertGreaterThan(10, count($doc['cases']));
    }

    public static function listCases(): array
    {
        $doc = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/skeleton-choices-list-cases.json'), true);
        $out = array();
        foreach ($doc['cases'] as $case) {
            $out[$case['name']] = array($case);
        }
        return $out;
    }

    /**
     * skeletonsList `choices`: tests/fixtures/skeleton-choices-list-cases.json,
     * shared with haxcms-nodejs listSkeletonChoices.
     */
    #[DataProvider('listCases')]
    public function testListCase(array $case): void
    {
        $this->assertSame($case['expect'], SkeletonChoices::listChoices($case['skeleton']));
    }
}

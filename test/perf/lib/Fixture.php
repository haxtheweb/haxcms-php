<?php
/**
 * perf<N> fixture sites for the load test: the same seeded generator, outline
 * shape and page bodies as haxcms-nodejs test/perf/fixture.cjs, so both
 * backends (and both harnesses) measure the same site. A course of modules >
 * lessons > pages, N pages in all; perf500 is the default.
 *
 * Talks to the server over the HTTP API only (login, POST system/api/v1/sites,
 * POST x/api/v1/items in batches), so it works against any HAXcms backend.
 */

final class PerfFixture
{
  const WORDS = 'design learning web component accessible content module lesson student '
    . 'outline theme performance memory render browser element structure semantic '
    . 'media assessment feedback revision understanding evidence platform portable';
  const LESSONS_PER_MODULE = 4;
  const PAGES_PER_LESSON = 5;
  const MAX_SIZE = 20000;

  /** Math.imul LCG from fixture.cjs: returns a closure giving floats in [0, 1). */
  public static function seededRandom($seed)
  {
    $state = $seed & 0xFFFFFFFF;
    return function () use (&$state) {
      $state = ($state * 1664525 + 1013904223) & 0xFFFFFFFF;
      return $state / 4294967296;
    };
  }

  private static function text(callable $rand)
  {
    $words = explode(' ', self::WORDS);
    $pick = function () use ($rand, $words) {
      return $words[(int) floor($rand() * count($words))];
    };
    $sentence = function ($n) use ($pick) {
      $out = array();
      for ($i = 0; $i < $n; $i++) {
        $out[] = $pick();
      }
      $text = implode(' ', $out);
      return strtoupper(substr($text, 0, 1)) . substr($text, 1) . '.';
    };
    $paragraph = function ($sentences) use ($sentence, $rand) {
      $out = array();
      for ($i = 0; $i < $sentences; $i++) {
        $out[] = $sentence(9 + (int) floor($rand() * 10));
      }
      return '<p>' . implode(' ', $out) . '</p>';
    };
    return array($sentence, $paragraph);
  }

  public static function pageBody(callable $rand)
  {
    list($sentence, $paragraph) = self::text($rand);
    $trim = function ($s) {
      return substr($s, 0, -1);
    };
    $blocks = array(
      function () use ($paragraph) {
        return $paragraph(3);
      },
      function () use ($sentence, $paragraph, $trim) {
        return '<h3>' . $trim($sentence(4)) . '</h3>' . $paragraph(2);
      },
      function () use ($sentence) {
        $items = '';
        for ($i = 0; $i < 5; $i++) {
          $items .= '<li>' . $sentence(7) . '</li>';
        }
        return '<ul>' . $items . '</ul>';
      },
      function () use ($sentence) {
        return '<blockquote>' . $sentence(16) . '</blockquote>';
      },
      function () use ($sentence, $trim) {
        return '<a11y-collapse heading="' . $trim($sentence(4)) . '"><p slot="content">'
          . $sentence(20) . '</p></a11y-collapse>';
      },
      function () use ($sentence, $trim) {
        return '<self-check title="Check your understanding" question="' . $trim($sentence(8))
          . '?"><p>' . $sentence(12) . '</p></self-check>';
      },
      function () use ($paragraph) {
        return '<grid-plate layout="1-1"><div slot="col-1">' . $paragraph(2)
          . '</div><div slot="col-2">' . $paragraph(2) . '</div></grid-plate>';
      },
      function () use ($sentence, $trim) {
        return '<accent-card accent-color="blue"><div slot="heading">' . $trim($sentence(3))
          . '</div><div slot="content">' . $sentence(14) . '</div></accent-card>';
      },
    );
    $parts = array($paragraph(5));
    $count = 4 + (int) floor($rand() * 6);
    for ($i = 0; $i < $count; $i++) {
      $parts[] = $blocks[(int) floor($rand() * count($blocks))]();
    }
    return implode('', $parts);
  }

  public static function slugify($title)
  {
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
  }

  public static function shape($name)
  {
    if (!preg_match('/^perf([0-9]+)$/', (string) $name, $m) || (int) $m[1] < 1 || (int) $m[1] > self::MAX_SIZE) {
      throw new InvalidArgumentException('fixture names are perf<N> with 1 <= N <= ' . self::MAX_SIZE . ', got: ' . $name);
    }
    $size = (int) $m[1];
    $perModule = 1 + self::LESSONS_PER_MODULE * (1 + self::PAGES_PER_LESSON);
    return array('size' => $size, 'modules' => (int) ceil($size / $perModule), 'seed' => $size);
  }

  /** The outline items (id, title, slug, parent, indent, order, contents). */
  public static function outline(array $shape)
  {
    $rand = self::seededRandom($shape['seed']);
    list($sentence) = self::text($rand);
    $items = array();
    $counter = 0;
    $add = function ($title, $parent, $indent, $order) use (&$items, &$counter, $shape, $rand) {
      $counter++;
      $id = 'item-perf-' . $shape['seed'] . '-' . str_pad((string) $counter, 5, '0', STR_PAD_LEFT);
      $items[] = array(
        'id' => $id,
        'title' => $title,
        'slug' => self::slugify($title),
        'parent' => $parent,
        'indent' => $indent,
        'order' => $order,
        'contents' => self::pageBody($rand),
      );
      return $id;
    };
    $full = function () use (&$items, $shape) {
      return count($items) >= $shape['size'];
    };
    $words = function ($n) use ($sentence) {
      return substr($sentence($n), 0, -1);
    };
    for ($m = 1; $m <= $shape['modules'] && !$full(); $m++) {
      $moduleId = $add('Module ' . $m . ': ' . $words(3), null, 0, $m - 1);
      for ($l = 1; $l <= self::LESSONS_PER_MODULE && !$full(); $l++) {
        $lessonId = $add('Lesson ' . $m . '.' . $l . ' ' . $words(3), $moduleId, 1, $l - 1);
        for ($p = 1; $p <= self::PAGES_PER_LESSON && !$full(); $p++) {
          $add('Page ' . $m . '.' . $l . '.' . $p . ' ' . $words(3), $lessonId, 2, $p - 1);
        }
      }
    }
    return $items;
  }

  /** Split at module boundaries into batches of about $target items. */
  public static function batches(array $items, $target)
  {
    $batches = array();
    $current = array();
    foreach ($items as $item) {
      if ($item['indent'] === 0 && count($current) >= $target) {
        $batches[] = $current;
        $current = array();
      }
      $current[] = $item;
    }
    if ($current) {
      $batches[] = $current;
    }
    return $batches;
  }
}

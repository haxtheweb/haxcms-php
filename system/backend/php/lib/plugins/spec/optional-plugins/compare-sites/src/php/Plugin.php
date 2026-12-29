<?php
// Compare sites (PHP). Mirrors src/nodejs/index.js and src/nodejs/compare.js; output must match.
class CompareSitesPlugin {
  const MAX_SITES = 10;
  const PAGE_SIZE = 50;
  const PAGE_SIZES = [25, 50, 100, 200];
  // under this share of pages in common, two sites are probably not versions of each other
  const RELATED_SHARE = 0.25;
  const MATCHED_BY = ['slug' => 'Address', 'id' => 'Page ID', 'title' => 'Title (a guess)'];
  const TITLE = 'Compare sites';
  const DESCRIPTION = 'How similar sites differ, and which one is likely the canonical one. Nothing here changes a site.';

  /**
   * Implements operation compareSitesScreen.
   *
   * Builds the comparison's screen for one query: the site picker, what sets each chosen site apart with the likely canonical one, and two of them page by page, one page side by side when a row is opened.
   *
   * @param object $ctx  Platform context (spec/13); $ctx->sites lists only what the person asking can open.
   * @param array  $req  query: [sites, a, b, show, open, page, pageSize].
   * @return array  A screen document (schema/admin-screen.schema.json).
   */
  public function compareSitesScreen($ctx, $req) {
    $q = $req['query'] ?? [];
    $all = $ctx->sites->list();
    if (count($all) < 2) { return ['title' => self::TITLE, 'description' => self::DESCRIPTION, 'query' => new stdClass(), 'blocks' => [self::notice('info', 'Comparing needs at least two sites that you can open here.')]]; }

    $names = self::chosen($q['sites'] ?? '', array_column($all, 'name'));
    $field = [
      'property' => 'sites', 'title' => 'Sites to compare', 'description' => 'Choose two or more, up to ' . self::MAX_SITES . '.', 'inputMethod' => 'select', 'multiple' => true,
      'options' => self::options($all),
    ];
    $sites = [];
    foreach ($names as $n) { $s = $ctx->sites->get($n); if ($s) { $sites[] = $s; } }
    if (count($sites) < 2) {
      $picked = implode(',', array_column($sites, 'name'));
      return ['title' => self::TITLE, 'description' => self::DESCRIPTION, 'query' => ['sites' => $picked], 'blocks' => [['type' => 'filters', 'fields' => [$field], 'values' => ['sites' => $picked]], self::notice('info', 'Choose two or more sites to compare.')]];
    }

    $wantA = $q['a'] ?? null;
    $wantB = $q['b'] ?? null;
    $ia = self::first($sites, function ($s) use ($wantA) { return $s['name'] === $wantA; }) ?? self::first($sites, function ($s) use ($wantB) { return $s['name'] !== $wantB; });
    $siteA = $sites[$ia];
    $nameA = $siteA['name'];
    $ib = self::first($sites, function ($s) use ($wantB, $nameA) { return $s['name'] === $wantB && $s['name'] !== $nameA; }) ?? self::first($sites, function ($s) use ($nameA) { return $s['name'] !== $nameA; });
    $siteB = $sites[$ib];
    $show = ($q['show'] ?? null) === 'all' ? 'all' : 'differences';
    $labelA = self::labelOf($siteA);
    $labelB = self::labelOf($siteB);
    $picked = self::options($sites);
    $values = ['sites' => implode(',', array_column($sites, 'name')), 'a' => $siteA['name'], 'b' => $siteB['name'], 'show' => $show];

    $pairs = self::pairPages($siteA['pages'], $siteB['pages']);
    $changed = [];
    foreach ($pairs as $i => $pair) {
      if (!$pair['a'] || !$pair['b']) { continue; }
      $left = $ctx->sites->content($siteA['name'], $pair['a']['id']);
      $right = $ctx->sites->content($siteB['name'], $pair['b']['id']);
      if (self::comparable($left ?? '', $siteA, $siteB) !== self::comparable($right ?? '', $siteA, $siteB)) { $changed[$i] = true; }
    }
    $rows = self::rowsOf($pairs, $changed, $labelA, $labelB);
    $of = function ($kind) use ($rows) { return count(array_filter($rows, function ($r) use ($kind) { return $r['kind'] === $kind; })); };
    $shown = $show === 'all' ? $rows : array_values(array_filter($rows, function ($r) { return $r['kind'] !== 'same'; }));
    $view = self::paging($q, count($shown));
    $list = self::facts($sites);
    $canonical = self::suggestion($list);
    $wantOpen = $q['open'] ?? null;
    $io = self::first($pairs, function ($pair) use ($wantOpen) { return self::keyOf($pair) === $wantOpen; });
    $open = $io === null ? null : $pairs[$io];

    $blocks = [
      [
        'type' => 'filters',
        'fields' => [
          $field,
          ['property' => 'a', 'title' => 'First site, page by page', 'inputMethod' => 'select', 'options' => $picked],
          ['property' => 'b', 'title' => 'Second site, page by page', 'inputMethod' => 'select', 'options' => $picked],
          ['property' => 'show', 'title' => 'Pages shown', 'inputMethod' => 'select', 'options' => ['differences' => 'Only differences', 'all' => 'Every page']],
        ],
        'values' => $values,
      ],
      self::notice($canonical['level'], $canonical['text']),
      [
        'type' => 'table',
        'caption' => 'Chosen sites',
        'columns' => [
          ['key' => 'site', 'label' => 'Site'],
          ['key' => 'pages', 'label' => 'Pages', 'kind' => 'number'],
          ['key' => 'newestEdit', 'label' => 'Newest page edit', 'kind' => 'time'],
          ['key' => 'editedSince', 'label' => 'Pages edited since created', 'kind' => 'number'],
          ['key' => 'onlyHere', 'label' => 'Pages only here', 'kind' => 'number'],
          ['key' => 'created', 'label' => 'Created', 'kind' => 'time'],
          ['key' => 'updated', 'label' => 'Last updated (any change)', 'kind' => 'time'],
          ['key' => 'domain', 'label' => 'Domain'],
          ['key' => 'remixedFrom', 'label' => 'Remixed from'],
        ],
        'rows' => array_map(function ($f) {
          $s = $f['site'];
          return [
            'site' => self::labelOf($s), 'pages' => count($s['pages']), 'newestEdit' => $f['newestEdit'], 'editedSince' => $f['editedSince'], 'onlyHere' => $f['onlyHere'],
            'created' => $s['created'], 'updated' => $s['updated'], 'domain' => $s['domain'] ?? '', 'remixedFrom' => $s['remixedFrom']['title'] ?? $s['remixedFrom']['source'] ?? '',
          ];
        }, $list),
      ],
    ];
    if (self::unrelated($pairs, $siteA, $siteB)) { $blocks[] = self::notice('warning', "$labelA and $labelB have few pages in common, so they may not be versions of the same site."); }
    $blocks[] = [
      'type' => 'stats',
      'items' => [
        ['label' => "Only in $labelA", 'value' => $of('onlyA')],
        ['label' => "Only in $labelB", 'value' => $of('onlyB')],
        ['label' => 'Changed', 'value' => $of('changed')],
        ['label' => 'Same', 'value' => $of('same')],
      ],
    ];
    if ($open) {
      $side = function ($site, $label, $page) use ($ctx) {
        return [
          'label' => $label,
          'detail' => $page ? $page['title'] . ', last edited ' . ($page['updated'] ? substr($page['updated'], 0, 10) : 'at an unknown date') : 'This site has no such page',
          'source' => $page ? ($ctx->sites->content($site['name'], $page['id']) ?? '') : null,
        ];
      };
      $blocks[] = ['type' => 'compare', 'caption' => ($open['a'] ?: $open['b'])['title'] . ": $labelA and $labelB", 'left' => $side($siteA, $labelA, $open['a']), 'right' => $side($siteB, $labelB, $open['b'])];
    }
    $blocks[] = [
      'type' => 'table',
      'caption' => $show === 'all' ? 'Every page' : 'Pages that differ',
      'columns' => [
        ['key' => 'page', 'label' => 'Page'],
        ['key' => 'address', 'label' => 'Address', 'kind' => 'code'],
        ['key' => 'status', 'label' => 'Status'],
        ['key' => 'differences', 'label' => 'What differs'],
        ['key' => 'matchedBy', 'label' => 'Matched by'],
        ['key' => 'updatedA', 'label' => "Edited in $labelA", 'kind' => 'time'],
        ['key' => 'updatedB', 'label' => "Edited in $labelB", 'kind' => 'time'],
      ],
      'rowKey' => 'key',
      'rowAction' => ['label' => 'Side by side', 'icon' => 'icons:compare-arrows', 'param' => 'open'],
      'rows' => array_map(function ($r) { return ['key' => $r['key']] + $r['cells']; }, array_slice($shown, ($view['page'] - 1) * $view['pageSize'], $view['pageSize'])),
      'empty' => 'These two sites hold the same pages with the same content.',
      'paging' => $view,
    ];
    return ['title' => self::TITLE, 'description' => self::DESCRIPTION, 'query' => $values + ($open ? ['open' => $wantOpen] : []) + ['page' => $view['page'], 'pageSize' => $view['pageSize']], 'blocks' => $blocks];
  }

  private static function notice($level, $text) { return ['type' => 'notice', 'level' => $level, 'text' => $text]; }
  private static function count($n, $one, $many) { return $n . ' ' . ($n === 1 ? $one : $many); }
  private static function labelOf($s) { return $s['title'] === $s['name'] ? $s['name'] : "{$s['title']} ({$s['name']})"; }

  // an object even when every name is a number, which a PHP array would turn into a list
  private static function options($sites) {
    $out = new stdClass();
    foreach ($sites as $s) { $out->{$s['name']} = self::labelOf($s); }
    return $out;
  }

  /** The index of the first entry the test accepts, or null. */
  private static function first($list, $test) {
    foreach ($list as $i => $x) { if ($test($x)) { return $i; } }
    return null;
  }

  /** The chosen sites' names: known ones only, each once, at most MAX_SITES. */
  private static function chosen($value, $known) {
    $names = [];
    foreach (explode(',', is_scalar($value) ? (string) $value : '') as $n) {
      $name = trim($n);
      if ($name !== '' && in_array($name, $known, true) && !in_array($name, $names, true)) { $names[] = $name; }
    }
    return array_slice($names, 0, self::MAX_SITES);
  }

  /** Pair the pages of two sites by address, then page id, then a title used once on each side (compare.js pairPages). */
  private static function pairPages($pagesA, $pagesB) {
    $found = [];
    $taken = [];
    foreach (['slug', 'id', 'title'] as $by) {
      $index = [];
      $usesA = [];
      $usesB = [];
      foreach ($pagesA as $p) { if ($p[$by] !== null) { $usesA[$p[$by]] = ($usesA[$p[$by]] ?? 0) + 1; } }
      foreach ($pagesB as $j => $p) {
        if ($p[$by] === null) { continue; }
        $usesB[$p[$by]] = ($usesB[$p[$by]] ?? 0) + 1;
        if (!isset($taken[$j]) && !isset($index[$p[$by]])) { $index[$p[$by]] = $j; }
      }
      foreach ($pagesA as $i => $p) {
        if (isset($found[$i]) || $p[$by] === null) { continue; }
        if ($by === 'title' && ($usesA[$p[$by]] !== 1 || ($usesB[$p[$by]] ?? 0) !== 1)) { continue; }
        $j = $index[$p[$by]] ?? null;
        if ($j === null || isset($taken[$j])) { continue; }
        $found[$i] = ['b' => $pagesB[$j], 'by' => $by];
        $taken[$j] = true;
      }
    }
    $pairs = [];
    foreach (self::outlineOrder($pagesA) as $i) { $pairs[] = ['a' => $pagesA[$i], 'b' => $found[$i]['b'] ?? null, 'by' => $found[$i]['by'] ?? null]; }
    foreach (self::outlineOrder($pagesB) as $j) { if (!isset($taken[$j])) { $pairs[] = ['a' => null, 'b' => $pagesB[$j], 'by' => null]; } }
    return $pairs;
  }

  /** Indexes of the pages as the site's menu orders them (compare.js outlineOrder). */
  private static function outlineOrder($pages) {
    $children = [];
    foreach ($pages as $i => $p) { $children[$p['parent'] ?? ''][] = $i; }
    foreach ($children as $k => $list) {
      usort($list, function ($x, $y) use ($pages) { return ($pages[$x]['order'] <=> $pages[$y]['order']) ?: $x - $y; });
      $children[$k] = $list;
    }
    $out = [];
    $seen = [];
    $stack = array_reverse($children[''] ?? []);
    while ($stack) {
      $i = array_pop($stack);
      if (isset($seen[$i])) { continue; }
      $seen[$i] = true;
      $out[] = $i;
      foreach (array_reverse($children[$pages[$i]['id']] ?? []) as $c) { $stack[] = $c; }
    }
    foreach ($pages as $i => $p) { if (!isset($seen[$i])) { $out[] = $i; } }
    return $out;
  }

  /** Page HTML without what differs only because of where the site lives: the address of either site's files folder. */
  private static function comparable($html, $siteA, $siteB) {
    $out = str_replace("\r\n", "\n", (string) $html);
    foreach ([$siteA, $siteB] as $s) { foreach ([$s['url'], $s['path']] as $base) { if ($base) { $out = str_replace($base . 'files/', 'files/', $out); } } }
    return preg_replace('/^[\s\x{FEFF}\x{A0}]+|[\s\x{FEFF}\x{A0}]+$/u', '', $out) ?? trim($out);
  }

  /** What sets each chosen site apart from the others. */
  private static function facts($sites) {
    $shared = array_fill(0, count($sites), []);
    for ($i = 0; $i < count($sites); $i++) {
      for ($j = $i + 1; $j < count($sites); $j++) {
        foreach (self::pairPages($sites[$i]['pages'], $sites[$j]['pages']) as $pair) {
          if (!$pair['a'] || !$pair['b']) { continue; }
          $shared[$i][$pair['a']['id']] = true;
          $shared[$j][$pair['b']['id']] = true;
        }
      }
    }
    $out = [];
    foreach ($sites as $i => $s) {
      $edits = array_values(array_filter(array_column($s['pages'], 'updated'), function ($t) { return $t !== null; }));
      sort($edits, SORT_STRING);
      $created = $s['created'];
      $out[] = [
        'site' => $s,
        'newestEdit' => $edits ? $edits[count($edits) - 1] : null,
        'editedSince' => $created === null ? null : count(array_filter($edits, function ($t) use ($created) { return strcmp($t, $created) > 0; })),
        'onlyHere' => count($s['pages']) - count($shared[$i]),
      ];
    }
    return $out;
  }

  /** The index of the entry with the highest value of $key, or null when there is a tie for it or nothing to compare. */
  private static function leader($list, $key) {
    $best = null;
    $tied = false;
    foreach ($list as $i => $f) {
      $v = $f[$key];
      if ($v === null || $v === 0) { continue; }
      if ($best === null || $v > $list[$best][$key]) { $best = $i; $tied = false; }
      elseif ($v === $list[$best][$key]) { $tied = true; }
    }
    return $tied ? null : $best;
  }

  /** Which site is likely canonical, with the reasons (compare.js suggestion). */
  private static function suggestion($list) {
    $newest = self::leader($list, 'newestEdit');
    $most = self::leader($list, 'onlyHere');
    $has = function ($i) use ($list) { return self::count($list[$i]['onlyHere'], 'page', 'pages') . ' no other site here has'; };
    $label = function ($i) use ($list) { return self::labelOf($list[$i]['site']); };
    if ($newest !== null && $most !== null && $newest !== $most) {
      return ['level' => 'warning', 'text' => 'No clear canonical site. ' . $label($newest) . ' has the newest page edit (' . substr($list[$newest]['newestEdit'], 0, 10) . '), but ' . $label($most) . ' has ' . $has($most) . '.'];
    }
    $best = $newest ?? $most;
    if ($best !== null) {
      $why = [];
      if ($newest !== null) { $why[] = 'the newest page edit (' . substr($list[$newest]['newestEdit'], 0, 10) . ')'; }
      if ($most !== null) { $why[] = $has($most); }
      $idle = '';
      foreach ($list as $i => $f) { if ($i !== $best && $f['editedSince'] === 0) { $idle .= ' ' . $label($i) . ' has had no page edited since it was created.'; } }
      return ['level' => 'success', 'text' => 'Likely canonical: ' . $label($best) . '. It has ' . implode(' and ', $why) . '.' . $idle];
    }
    $dated = array_values(array_filter($list, function ($f) { return $f['site']['created'] !== null; }));
    usort($dated, function ($x, $y) { return strcmp($x['site']['created'], $y['site']['created']); });
    if (count($dated) === count($list) && $dated[0]['site']['created'] !== $dated[1]['site']['created']) {
      return ['level' => 'info', 'text' => 'No site here has newer page edits or more pages of its own than the rest. ' . self::labelOf($dated[0]['site']) . ' was created first (' . substr($dated[0]['site']['created'], 0, 10) . '), so it is likely the original.'];
    }
    return ['level' => 'info', 'text' => 'Nothing here says which site is canonical: none has newer page edits or more pages of its own than the rest.'];
  }

  /** What differs between the two versions of a paired page, in words. */
  private static function differences($pair, $counterpart, $contentChanged) {
    $a = $pair['a'];
    $b = $pair['b'];
    $out = [];
    if ($a['title'] !== $b['title']) { $out[] = 'Title'; }
    if ($a['slug'] !== $b['slug']) { $out[] = 'Address'; }
    if (($a['parent'] === null ? null : ($counterpart[$a['parent']] ?? '')) !== $b['parent']) { $out[] = 'Moved'; }
    if ($a['published'] !== $b['published']) { $out[] = 'Published'; }
    if ($contentChanged) { $out[] = 'Content'; }
    return $out;
  }

  private static function keyOf($pair) { return ($pair['a'] ? $pair['a']['id'] : '') . '|' . ($pair['b'] ? $pair['b']['id'] : ''); }

  /** The table rows, one per pair. */
  private static function rowsOf($pairs, $changed, $labelA, $labelB) {
    $counterpart = [];
    foreach ($pairs as $x) { if ($x['a'] && $x['b']) { $counterpart[$x['a']['id']] = $x['b']['id']; } }
    $rows = [];
    foreach ($pairs as $i => $pair) {
      $a = $pair['a'];
      $b = $pair['b'];
      $p = $a ?: $b;
      $diffs = $a && $b ? self::differences($pair, $counterpart, isset($changed[$i])) : [];
      $kind = !$b ? 'onlyA' : (!$a ? 'onlyB' : ($diffs ? 'changed' : 'same'));
      $rows[] = [
        'key' => self::keyOf($pair),
        'kind' => $kind,
        'cells' => [
          'page' => $a && $b && $a['title'] !== $b['title'] ? "{$a['title']} / {$b['title']}" : $p['title'],
          'address' => $p['slug'] ?? '',
          'status' => ['onlyA' => "Only in $labelA", 'onlyB' => "Only in $labelB", 'changed' => 'Changed', 'same' => 'Same'][$kind],
          'differences' => implode(', ', $diffs),
          'matchedBy' => $pair['by'] ? self::MATCHED_BY[$pair['by']] : '',
          'updatedA' => $a ? $a['updated'] : null,
          'updatedB' => $b ? $b['updated'] : null,
        ],
      ];
    }
    return $rows;
  }

  /** Whether two sites have too little in common to be versions of each other. */
  private static function unrelated($pairs, $siteA, $siteB) {
    $smaller = min(count($siteA['pages']), count($siteB['pages']));
    return $smaller > 0 && count(array_filter($pairs, function ($x) { return $x['a'] && $x['b']; })) / $smaller < self::RELATED_SHARE;
  }

  private static function paging($q, $total) {
    $wanted = filter_var($q['pageSize'] ?? null, FILTER_VALIDATE_INT);
    $pageSize = $wanted !== false && $wanted >= 1 ? min($wanted, 200) : self::PAGE_SIZE;
    $last = max(1, (int) ceil($total / $pageSize));
    $asked = filter_var($q['page'] ?? null, FILTER_VALIDATE_INT);
    return ['page' => $asked !== false && $asked >= 1 ? min($asked, $last) : 1, 'pageSize' => $pageSize, 'total' => $total, 'pageSizes' => self::PAGE_SIZES];
  }
}

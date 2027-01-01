<?php
// Views (PHP). Mirrors src/nodejs/index.js; both must answer the same and write identical bytes.
class ViewsPlugin {
  const DAY = 86400000;
  const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
  // a field a plugin adds to pages is named after the plugin and the field
  const NAME = '/^[a-z][A-Za-z0-9]{0,79}$/D';
  // one of the site's own (own()), or <plugin id>.<source>
  const SOURCE = '/^([a-z][a-z0-9]*(-[a-z0-9]+)*\.)?[a-z][a-z0-9]*(-[a-z0-9]+)*$/D';
  // what each type of field can be asked; link and image fields are only shown
  const OPS = ['text' => ['is', 'isNot', 'contains', 'empty'], 'tags' => ['is', 'isNot', 'empty'], 'page' => ['is', 'isNot', 'empty'], 'date' => ['after', 'before', 'lastDays', 'olderThan', 'empty'], 'number' => ['is', 'more', 'less', 'empty'], 'link' => [], 'image' => ['empty']];
  // in a filter on a page or on tags: the page the view is on, or its tags
  const THIS_PAGE = '@page';
  const DISPLAYS = ['collection', 'table', 'grid', 'carousel', 'image-gallery', 'media-playlist', 'list', 'content', 'accordion', 'tabs', 'timeline', 'chart', 'tree', 'downloads', 'number'];
  const MAX_LIMIT = 200;
  const MAX_FILTERS = 20;
  // a static copy has no server to search with, so the file of a view with a search box carries more than it shows at first
  const MAX_SEARCHABLE = 500;
  // a view about the page it is on is worked out for every page, from no more than these
  const MAX_KEPT = 2000;
  const MAX_VIEWS = 500;
  // how many fields visitors can filter by, and how many values one offers or a group is counted for
  const MAX_CHOICES = 4;
  const MAX_VALUES = 100;
  const WORDS_A_MINUTE = 225;

  private function isEditor($user) { return is_array($user) && (bool) array_intersect(['admin', 'editor'], $user['roles'] ?? []); }
  private function bad($status, $error) { return ['status' => $status, 'body' => ['error' => $error]]; }
  private function text($v) { return is_string($v) || is_int($v) || is_float($v) ? trim((string) $v) : ''; }
  private function lower($v) { return mb_strtolower((string) $v, 'UTF-8'); }
  private function cut($v, $most) { return mb_substr($v, 0, $most, 'UTF-8'); }
  private function strip($v) { return trim(preg_replace('/\s+/u', ' ', preg_replace('/<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', ' ', (string) ($v ?? '')))); }
  // unix seconds or milliseconds (both appear in site.json) to an ISO date-time, or '' when there is none
  private function iso($v) {
    if ($v === null || $v === '' || !is_numeric($v) || $v + 0 <= 0) { return ''; }
    $n = $v + 0;
    $ms = (int) floor($n < 1e12 ? $n * 1000 : $n);
    return $ms < 253402300800000 ? gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000) : '';
  }
  private function tagsOf($record) {
    $tags = $record['metadata']['tags'] ?? null;
    $list = is_array($tags) ? $tags : (is_string($tags) ? explode(',', $tags) : []);
    $out = [];
    foreach ($list as $t) {
      if (!is_string($t) && !is_int($t) && !is_float($t)) { continue; }
      $t = trim((string) $t);
      if ($t !== '' && !in_array($t, $out, true)) { $out[] = $t; }
    }
    return $out;
  }

  // ---- a view as it is kept ----
  /** The view, cleaned, or a message saying what is wrong with it. Every writer and every shipped view goes through here. */
  private function checked($record) {
    $no = function ($message) { return ['view' => null, 'message' => $message]; };
    $r = is_array($record) ? $record : [];
    $title = $this->text($r['title'] ?? null);
    if ($title === '') { return $no('A view needs a title'); }
    if (mb_strlen($title, 'UTF-8') > 200) { return $no('A title is at most 200 characters'); }
    $source = $this->text($r['source'] ?? null);
    if (!preg_match(self::SOURCE, $source)) { return $no('Choose where the view reads from'); }
    $filters = $r['filters'] ?? [];
    if (!is_array($filters) || !array_is_list($filters) || count($filters) > self::MAX_FILTERS) { return $no('A view has at most ' . self::MAX_FILTERS . ' filters'); }
    $kept = [];
    foreach ($filters as $f) {
      $f = is_array($f) ? $f : [];
      $field = $this->text($f['field'] ?? null);
      $op = $this->text($f['op'] ?? null);
      $value = $this->text($f['value'] ?? null);
      if (!preg_match(self::NAME, $field) || !in_array($op, array_merge(...array_values(self::OPS)), true)) { return $no('A filter names a field and how to compare it'); }
      // a filter that is left empty would match nothing or everything; neither is what was meant
      if ($value === '' && $op !== 'empty') { return $no('Give each filter a value, or remove it'); }
      if (mb_strlen($value, 'UTF-8') > 500) { return $no("A filter's value is at most 500 characters"); }
      if (in_array($op, ['after', 'before'], true) && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) { return $no('Write a date like 2027-01-15'); }
      if (in_array($op, ['lastDays', 'olderThan'], true) && !preg_match('/^[1-9]\d{0,4}$/D', $value)) { return $no('Give a number of days, such as 30'); }
      if (in_array($op, ['more', 'less'], true) && !preg_match('/^-?\d{1,15}(\.\d{1,6})?$/D', $value)) { return $no('Give a number to compare with'); }
      $kept[] = ['field' => $field, 'op' => $op, 'value' => $op === 'empty' ? '' : $value];
    }
    $sort = $this->text($r['sort'] ?? null);
    if ($sort !== '' && !preg_match(self::NAME, preg_replace('/^-/', '', $sort))) { return $no('A view is sorted by one of its fields'); }
    $limit = ($r['limit'] ?? null) === null || $r['limit'] === '' ? 25 : $r['limit'];
    if (!is_numeric($limit) || $limit + 0 != (int) $limit || $limit < 1 || $limit > self::MAX_LIMIT) { return $no('A view shows 1 to ' . self::MAX_LIMIT . ' records'); }
    $fields = $r['fields'] ?? [];
    $named = is_array($fields) && array_is_list($fields) && count($fields) <= 50;
    foreach ($named ? $fields : [] as $f) { $named = $named && is_string($f) && preg_match(self::NAME, $f); }
    if (!$named) { return $no('Fields are named by the source'); }
    $display = $this->text($r['display'] ?? null);
    $display = $display === '' ? 'collection' : $display;
    if (!in_array($display, self::DISPLAYS, true) && !(str_contains($display, '.') && preg_match(self::SOURCE, $display))) { return $no('"' . $this->cut($display, 40) . '" is not a way to show a view'); }
    $group = $this->text($r['group'] ?? null);
    if ($group !== '' && !preg_match(self::NAME, $group)) { return $no("Records are grouped by one of the source's fields"); }
    $choices = $r['visitorFilters'] ?? [];
    $named = is_array($choices) && array_is_list($choices) && count($choices) <= self::MAX_CHOICES;
    foreach ($named ? $choices : [] as $f) { $named = $named && is_string($f) && preg_match(self::NAME, $f); }
    if (!$named) { return $no('Visitors can filter by at most ' . self::MAX_CHOICES . " of the source's fields"); }
    $from = is_array($r['sourcePlugin'] ?? null) ? $r['sourcePlugin'] : [];
    $view = ['uuid' => $this->text($r['uuid'] ?? null), 'title' => $title, 'description' => $this->cut($this->text($r['description'] ?? null), 500), 'source' => $source, 'filters' => $kept, 'sort' => $sort, 'limit' => (int) $limit, 'fields' => array_values(array_unique($fields)), 'display' => $display, 'search' => ($r['search'] ?? false) === true] + (($r['private'] ?? null) === true ? ['private' => true] : []) + (($r['download'] ?? null) === true ? ['download' => true] : []) + (($r['feed'] ?? null) === true && ($r['private'] ?? null) !== true && !$this->isHere(['filters' => $kept]) ? ['feed' => true] : []) + ($group !== '' ? ['group' => $group] : []) + ($choices ? ['visitorFilters' => array_values(array_unique($choices))] : []) + (($r['paging'] ?? null) === true ? ['paging' => true] : []);
    $id = $this->cut($this->text($from['id'] ?? null), 80);
    if ($id !== '') { $view['sourcePlugin'] = ['id' => $id, 'title' => $this->cut($this->text($from['title'] ?? null), 200) ?: $id]; }
    return ['view' => $view, 'message' => null];
  }
  /** Whether what a view shows depends on the page it is on. A feed has no page, so such a view is never one. */
  private function isHere($view) { return in_array(self::THIS_PAGE, array_column($view['filters'], 'value'), true); }
  private function typesOf($source) { return array_column($source['fields'], 'type', 'name'); }
  /** What does not fit the source a view reads from, as a message, or ''. */
  private function misfit($view, $source) {
    $types = $this->typesOf($source);
    // Security (private fields): a public view can't show, filter or sort by one, so nothing it answers hints at the value
    if (!$this->isHidden($view, $source)) {
      $asked = array_merge(array_column($view['filters'], 'field'), [preg_replace('/^-/', '', $view['sort']), $view['group'] ?? ''], $view['fields'], $view['visitorFilters'] ?? []);
      foreach ($source['fields'] as $f) { if (!empty($f['private']) && in_array($f['name'], $asked, true)) { return "\"{$f['name']}\" is only for private views"; } }
    }
    foreach ($view['filters'] as $f) {
      if (!isset($types[$f['field']])) { return "{$source['title']} has no field \"{$f['field']}\""; }
      if (!in_array($f['op'], self::OPS[$types[$f['field']]], true)) { return "\"{$f['field']}\" can't be compared that way"; }
      if ($f['value'] === self::THIS_PAGE && !in_array($types[$f['field']], ['page', 'tags'], true)) { return "\"{$f['field']}\" can't be compared with the page it is on"; }
    }
    $sort = preg_replace('/^-/', '', $view['sort']);
    if ($sort !== '' && (!isset($types[$sort]) || in_array($types[$sort], ['tags', 'page', 'link', 'image'], true))) { return "{$source['title']} can't be sorted by \"$sort\""; }
    if (!empty($view['group']) && !in_array($types[$view['group']] ?? '', ['text', 'tags', 'date'], true)) { return "{$source['title']} can't be grouped by \"{$view['group']}\""; }
    foreach ($view['visitorFilters'] ?? [] as $f) { if (!in_array($types[$f] ?? '', ['text', 'tags'], true)) { return "Visitors can't filter {$source['title']} by \"$f\""; } }
    foreach ($view['fields'] as $f) { if (!isset($types[$f])) { return "{$source['title']} has no field \"$f\""; } }
    return '';
  }

  // ---- where records come from ----
  private function own() {
    $files = [
      ['name' => 'title', 'title' => 'Name', 'type' => 'text'],
      ['name' => 'kind', 'title' => 'Kind', 'type' => 'text'],
      ['name' => 'size', 'title' => 'Size (KB)', 'type' => 'number'],
      ['name' => 'created', 'title' => 'Added', 'type' => 'date'],
      ['name' => 'folder', 'title' => 'Folder', 'type' => 'text'],
      ['name' => 'width', 'title' => 'Width', 'type' => 'number'],
      ['name' => 'height', 'title' => 'Height', 'type' => 'number'],
      ['name' => 'pages', 'title' => 'Pages that use it', 'type' => 'tags'],
      ['name' => 'image', 'title' => 'Image', 'type' => 'image'],
      ['name' => 'url', 'title' => 'Link', 'type' => 'link'],
      ['name' => 'page', 'title' => 'On the page', 'type' => 'page', 'show' => false],
    ];
    $own = [
      ['id' => 'pages', 'title' => 'Pages', 'fields' => [
        ['name' => 'title', 'title' => 'Title', 'type' => 'text'],
        ['name' => 'description', 'title' => 'Description', 'type' => 'text'],
        ['name' => 'tags', 'title' => 'Tags', 'type' => 'tags'],
        ['name' => 'created', 'title' => 'Created', 'type' => 'date'],
        ['name' => 'updated', 'title' => 'Updated', 'type' => 'date'],
        ['name' => 'image', 'title' => 'Image', 'type' => 'image'],
        ['name' => 'slug', 'title' => 'Link', 'type' => 'link'],
        ['name' => 'order', 'title' => 'Order in the site', 'type' => 'number', 'show' => false],
        ['name' => 'parent', 'title' => 'Parent page', 'type' => 'page', 'show' => false],
        ['name' => 'within', 'title' => 'Anywhere under', 'type' => 'page', 'show' => false],
        ['name' => 'page', 'title' => 'The page itself', 'type' => 'page', 'show' => false],
        // extra: shown only where it is chosen, so a view that shows every field stays as it was
        ['name' => 'type', 'title' => 'Page type', 'type' => 'text', 'extra' => true],
        ['name' => 'readTime', 'title' => 'Reading time (minutes)', 'type' => 'number', 'extra' => true],
      ], 'plugin' => null],
      ['id' => 'tags', 'title' => 'Tags', 'fields' => [['name' => 'title', 'title' => 'Tag', 'type' => 'text'], ['name' => 'count', 'title' => 'Count', 'type' => 'number']], 'plugin' => null],
      ['id' => 'files', 'title' => 'Files', 'fields' => $files, 'plugin' => null],
      ['id' => 'reports', 'title' => 'Site totals', 'fields' => [['name' => 'title', 'title' => 'Total', 'type' => 'text'], ['name' => 'about', 'title' => 'About', 'type' => 'text'], ['name' => 'count', 'title' => 'Count', 'type' => 'number']], 'plugin' => null],
    ];
    // what only people who can edit the site may list
    $own[] = ['id' => 'all-pages', 'title' => 'All pages', 'private' => true, 'fields' => array_merge($own[0]['fields'], [['name' => 'status', 'title' => 'Status', 'type' => 'text']]), 'plugin' => null];
    $own[] = ['id' => 'all-files', 'title' => 'All files', 'private' => true, 'fields' => array_merge($files, [['name' => 'uses', 'title' => 'Places that use it', 'type' => 'number']]), 'plugin' => null];
    $f = function ($name, $title, $type = 'text') { return ['name' => $name, 'title' => $title, 'type' => $type] + ($type === 'page' ? ['show' => false] : []); };
    $own[] = ['id' => 'regions', 'title' => 'Regions', 'private' => true, 'fields' => [$f('title', 'Title'), $f('region', 'Region'), $f('visibility', 'Shows on'), $f('pageTitle', 'Page'), $f('page', 'On the page', 'page')], 'plugin' => null];
    $own[] = ['id' => 'templates', 'title' => 'Templates', 'private' => true, 'fields' => [$f('title', 'Title'), $f('description', 'Description'), $f('kind', 'Kind'), $f('tags', 'Tags', 'tags'), $f('designSystem', 'Design system'), $f('author', 'Author'), $f('files', 'Files', 'number')], 'plugin' => null];
    $own[] = ['id' => 'views', 'title' => 'Saved views', 'private' => true, 'fields' => [$f('title', 'Title'), $f('description', 'Description'), $f('source', 'Source'), $f('display', 'Display as'), $f('access', 'Who sees it'), $f('plugin', 'Plugin'), $f('pages', 'Pages that show it', 'tags'), $f('uses', 'Places that show it', 'number'), $f('page', 'On the page', 'page')], 'plugin' => null];
    return $own;
  }
  /** The pages any visitor can open, or every page with its status, in the order of the site's menu. */
  private function pageRecords($ctx, $searching, $everyone = true, $wanted = [], $added = []) {
    $all = array_values($ctx->entities->list('page'));
    $open = array_flip(array_column($ctx->entities->list('page', ['listed' => true]), 'id'));
    $byId = array_column($all, null, 'id');
    $parentOf = function ($p) use ($byId) { $v = $p['parent'] ?? null; return $v !== null && $v !== '' && isset($byId[$v]) ? $v : ''; };
    $under = [];
    foreach ($all as $at => $p) { $under[$parentOf($p)][] = ['p' => $p, 'at' => $at, 'order' => is_numeric($p['order'] ?? null) ? $p['order'] + 0 : 0]; }
    $out = [];
    $seen = [];
    $walk = function ($parent, $within) use (&$walk, &$out, &$seen, $under, $open, $parentOf, $searching, $everyone, $wanted, $added) {
      $list = $under[$parent] ?? [];
      usort($list, function ($a, $b) { return ($a['order'] <=> $b['order']) ?: ($a['at'] <=> $b['at']); });
      foreach ($list as $x) {
        $p = $x['p'];
        if (isset($seen[$p['id']])) { continue; }
        $seen[$p['id']] = true;
        if (isset($open[$p['id']]) || !$everyone) {
          $m = is_array($p['metadata'] ?? null) ? $p['metadata'] : [];
          $slug = $this->text($p['slug'] ?? null);
          $record = ['id' => $p['id'], 'title' => $this->text($p['title'] ?? null), 'description' => $this->strip($p['description'] ?? ''), 'tags' => $this->tagsOf($p), 'created' => $this->iso($m['created'] ?? null), 'updated' => $this->iso($m['updated'] ?? null) ?: $this->iso($m['created'] ?? null), 'image' => $this->text($m['image'] ?? null), 'slug' => $slug !== '' ? $slug : $p['id'], 'order' => count($out) + 1, 'parent' => $parentOf($p), 'within' => $within, 'page' => $p['id'], 'type' => $this->text($m['pageType'] ?? null)];
          // counting words reads the whole page, so only for a view that asks
          if (in_array('readTime', $wanted, true)) { $record['readTime'] = (int) ceil($this->wordsIn($p['content'] ?? '') / self::WORDS_A_MINUTE); }
          foreach ($added as $f) { $v = is_array($m['plugins'][$f['plugin']] ?? null) ? ($m['plugins'][$f['plugin']][$f['field']] ?? null) : null; $record[$f['name']] = $f['type'] === 'date' && (is_int($v) || is_float($v)) ? $this->iso($v) : (is_bool($v) ? ($v ? 'true' : 'false') : $v); }
          if (!$everyone) { $record['status'] = isset($open[$p['id']]) ? 'published' : (array_key_exists('published', $m) && $this->isOff($m['published']) ? 'unpublished' : 'hidden'); }
          if ($searching) { $record['search'] = $this->strip($p['content'] ?? ''); }
          $out[] = $record;
        }
        $walk($p['id'], array_merge($within, [$p['id']]));
      }
    };
    $walk('', []);
    return $out;
  }
  private function wordsIn($content) { $said = $this->strip($content); return $said === '' ? 0 : count(explode(' ', $said)); }
  private function tagRecords($ctx) {
    $counts = [];
    foreach ($ctx->entities->list('page', ['listed' => true]) as $p) { foreach ($this->tagsOf($p) as $t) { $counts[$t] = ($counts[$t] ?? 0) + 1; } }
    $out = [];
    // a tag that is a number is an integer key here
    foreach ($counts as $tag => $count) { $out[] = ['id' => (string) $tag, 'title' => (string) $tag, 'count' => $count]; }
    return $out;
  }

  // ---- files ----
  private function isOff($v) { return $v === false || $v === 0 || ((is_string($v) || is_int($v)) && in_array($this->lower($v), ['false', '0', 'no', 'off'], true)); }
  private function kindOfFile($type) {
    if (preg_match('#^(image|video|audio)/#', $type, $m)) { return $m[1]; }
    return preg_match('#^(text/|application/(pdf|rtf|msword|epub\+zip|vnd\.(ms-|openxmlformats-|oasis\.)))#', $type) ? 'document' : 'other';
  }
  /** Every file some content or metadata names: by its address, however it is encoded, or by its uuid. */
  private function namedIn($value, &$found = []) {
    if (is_array($value) || is_object($value)) { foreach ((array) $value as $v) { $this->namedIn($v, $found); } return $found; }
    if (!is_string($value)) { return $found; }
    if (preg_match(self::UUID, $this->lower($value))) { $found[$this->lower($value)] = true; }
    if (!str_contains($value, 'files/')) { return $found; }
    $said = str_replace('&amp;', '&', $value);
    // to the first space (one of several in a srcset), and to the end of the attribute (a name with spaces in it)
    foreach (['~files/[^"\'<>\\\\?#\s]+~', '~files/[^"\'<>\\\\?#\n]+~'] as $pattern) {
      preg_match_all($pattern, $said, $m);
      foreach ($m[0] as $at) {
        foreach ([$at, preg_replace('/[),;.\s]+$/', '', $at)] as $v) {
          $plain = rawurldecode($v);
          $found[$v] = true;
          $found[mb_check_encoding($plain, 'UTF-8') ? $plain : $v] = true;
        }
      }
    }
    return $found;
  }
  /**
   * The site's files. For everyone, only those a page they can open uses, and only those pages are named: never what is
   * in the folder. For editors, all of them, with how many pages, regions and site settings use each.
   */
  private function fileRecords($ctx, $everyone) {
    $files = array_filter($ctx->entities->list('file'), function ($f) { return str_starts_with($this->text($f['path'] ?? null), 'files/') && $this->text($f['uuid'] ?? null) !== ''; });
    if (!$files) { return []; }
    $pages = [];
    foreach ($ctx->entities->list('page', $everyone ? ['listed' => true] : []) as $p) {
      $title = $this->text($p['title'] ?? null);
      $names = [];
      $pages[] = ['id' => $p['id'], 'title' => $title !== '' ? $title : $p['id'], 'names' => $this->namedIn([$p['content'] ?? '', $p['metadata'] ?? []], $names)];
    }
    $others = [];
    if (!$everyone) {
      foreach ($ctx->entities->list('region') as $r) { $names = []; $others[] = $this->namedIn([$r['content'] ?? '', $r['metadata'] ?? []], $names); }
      $site = $ctx->entities->get('site') ?: [];
      $names = [];
      $others[] = $this->namedIn([$site['description'] ?? '', $site['metadata'] ?? []], $names);
    }
    $out = [];
    foreach ($files as $f) {
      $path = $this->text($f['path']);
      $id = $this->text($f['uuid']);
      $uses = function ($names) use ($path, $id) { return isset($names[$path]) || isset($names[$this->lower($id)]); };
      $on = array_values(array_filter($pages, function ($p) use ($uses) { return $uses($p['names']); }));
      if ($everyone && !$on) { continue; }
      $kind = $this->kindOfFile($this->lower($this->text($f['mimetype'] ?? null)));
      $parts = explode('/', $path);
      $url = implode('/', array_map('rawurlencode', $parts));
      $name = $this->text($f['name'] ?? null);
      $bytes = $f['size'] ?? 0;
      $side = function ($v) { return is_numeric($v) && $v > 0 ? $v + 0 : null; };
      $out[] = [
        'id' => $id, 'title' => $name !== '' ? $name : end($parts), 'kind' => $kind, 'size' => is_numeric($bytes) ? floor($bytes / 102.4 + 0.5) / 10 : null, 'created' => $this->iso($f['dateCreated'] ?? null),
        'folder' => implode('/', array_slice($parts, 1, -1)), 'width' => $side($f['width'] ?? null), 'height' => $side($f['height'] ?? null),
        'pages' => array_values(array_unique(array_column($on, 'title'))), 'image' => $kind === 'image' ? $url : '', 'url' => $url, 'page' => array_column($on, 'id'), 'uses' => count($on) + count(array_filter($others, $uses)), 'path' => $path,
      ];
    }
    usort($out, function ($a, $b) { return strcmp($a['path'], $b['path']); });
    return $out;
  }

  // ---- the site as a whole ----
  /** Totals over the pages any visitor can open, and what those pages use. Nothing else is counted. */
  private function totalRecords($ctx) {
    $pages = array_values($ctx->entities->list('page', ['listed' => true]));
    $files = $this->fileRecords($ctx, true);
    $since = $ctx->now() - 30 * self::DAY;
    $words = 0;
    $changed = 0;
    $tags = [];
    foreach ($pages as $p) {
      $words += $this->wordsIn($p['content'] ?? '');
      $m = is_array($p['metadata'] ?? null) ? $p['metadata'] : [];
      $at = $this->iso($m['updated'] ?? null) ?: $this->iso($m['created'] ?? null);
      if ($at !== '' && strtotime($at) * 1000 >= $since) { $changed++; }
      foreach ($this->tagsOf($p) as $t) { $tags[$t] = true; }
    }
    $rows = [
      ['pages', 'Pages', 'Pages', count($pages)],
      ['pages-changed', 'Pages changed in the last 30 days', 'Pages', $changed],
      ['words', 'Words', 'Pages', $words],
      ['read-time', 'Minutes of reading', 'Pages', (int) ceil($words / self::WORDS_A_MINUTE)],
      ['tags', 'Tags', 'Pages', count($tags)],
      ['files', 'Files', 'Files', count($files)],
    ];
    $kinds = array_count_values(array_column($files, 'kind'));
    foreach (['image' => 'Images', 'video' => 'Videos', 'audio' => 'Audio', 'document' => 'Documents', 'other' => 'Other files'] as $kind => $title) { $rows[] = ["files-$kind", $title, 'Files', $kinds[$kind] ?? 0]; }
    return array_map(function ($r) { return array_combine(['id', 'title', 'about', 'count'], $r); }, $rows);
  }
  // ---- what else core keeps, for people who can edit the site ----
  private function titleOf($p) { $title = $this->text($p['title'] ?? null); return $title !== '' ? $title : $p['id']; }
  private function regionRecords($ctx) {
    $titles = [];
    foreach ($ctx->entities->list('page') as $p) { $titles[$p['id']] = $this->titleOf($p); }
    $where = ['everywhere' => 'Every page', 'page' => 'One page', 'pageAndChildren' => 'A page and those under it'];
    $out = [];
    foreach ($ctx->entities->list('region') as $r) {
      $m = is_array($r['metadata'] ?? null) ? $r['metadata'] : [];
      $region = $this->text($m['region'] ?? null);
      $page = ($m['visibility'] ?? null) === 'everywhere' ? '' : $this->text($m['page'] ?? null);
      $id = $this->text($r['id'] ?? null);
      $title = $this->text($r['title'] ?? null);
      $out[] = ['id' => $id, 'title' => $title !== '' ? $title : ($region !== '' ? $region : $id), 'region' => $region, 'visibility' => $where[$this->text($m['visibility'] ?? null)] ?? '', 'pageTitle' => $titles[$page] ?? '', 'page' => $page];
    }
    return $out;
  }
  private function templateRecords($ctx) {
    $out = [];
    foreach ($ctx->entities->list('template') as $r) {
      $m = is_array($r['metadata'] ?? null) ? $r['metadata'] : [];
      $id = $this->text($r['id'] ?? null);
      $title = $this->text($r['title'] ?? null);
      $out[] = ['id' => $id, 'title' => $title !== '' ? $title : $id, 'description' => $this->text($m['description'] ?? null), 'kind' => $this->text($m['templateType'] ?? null), 'tags' => $this->tagsOf($r), 'designSystem' => $this->text($m['designSystem'] ?? null), 'author' => $this->text($m['author'] ?? null), 'files' => is_array($m['files'] ?? null) ? count($m['files']) : 0];
    }
    return $out;
  }
  /** The views there are, and where each is shown. */
  private function viewRecords($ctx) {
    $sources = array_column($this->sourcesOf($ctx), null, 'id');
    $pages = [];
    foreach ($ctx->entities->list('page') as $p) { $pages[] = ['id' => $p['id'], 'title' => $this->titleOf($p), 'shows' => $this->embedded($p['content'] ?? '')]; }
    $regions = [];
    foreach ($ctx->entities->list('region') as $r) { $regions[] = $this->embedded($r['content'] ?? ''); }
    $out = [];
    foreach ($this->allViews($ctx) as $r) {
      $view = $this->checked($r)['view'];
      if (!$view) { continue; }
      $source = $sources[$view['source']] ?? null;
      $on = array_values(array_filter($pages, function ($p) use ($view) { return in_array($view['uuid'], $p['shows'], true); }));
      $uses = count($on) + count(array_filter($regions, function ($shows) use ($view) { return in_array($view['uuid'], $shows, true); }));
      $out[] = ['id' => $view['uuid'], 'title' => $view['title'], 'description' => $view['description'], 'source' => $source ? $source['title'] : $view['source'], 'display' => $view['display'], 'access' => $this->isHidden($view, $source ?: []) ? 'private' : 'public', 'plugin' => $this->text($r['shipped']['title'] ?? null), 'pages' => array_column($on, 'title'), 'uses' => $uses, 'page' => array_column($on, 'id')];
    }
    usort($out, function ($a, $b) { return strcmp($this->lower($a['title']), $this->lower($b['title'])) ?: strcmp($a['id'], $b['id']); });
    return $out;
  }

  // ---- what plugins offer ----
  /** The records of an entity that says what a view can use (spec/04). A date kept as a unix time is read as one. */
  private function entityRecords($ctx, $entity) {
    $out = [];
    foreach ($ctx->entities->list($entity['type']) as $r) {
      $record = ['id' => $this->text($r[$entity['primaryKey']] ?? null)];
      if ($record['id'] === '') { continue; }
      foreach ($entity['from'] as $f) {
        $v = $r[$f['from']] ?? null;
        $record[$f['name']] = $f['type'] === 'date' && (is_int($v) || is_float($v)) ? $this->iso($v) : $v;
      }
      $out[] = $record;
    }
    return $out;
  }
  /** Every source a view can read now: the site's own, what active plugins offer (views.source), and their entities that say what a view can use. */
  private function sourcesOf($ctx) {
    $out = $this->own();
    // the fields plugins add to pages, for both lists of pages
    $known = array_column($out[0]['fields'], 'name');
    $added = [];
    $more = [];
    foreach ($ctx->entities->viewFields('page') as $f) {
      if (!preg_match(self::NAME, $f['name']) || in_array($f['name'], $known, true)) { continue; }
      $added[] = ['name' => $f['name'], 'type' => $f['type'], 'plugin' => $f['plugin']['id'], 'field' => $f['field']];
      $more[] = ['name' => $f['name'], 'title' => "{$f['title']} ({$f['plugin']['title']})", 'type' => $f['type'], 'extra' => true] + (!empty($f['private']) ? ['private' => true] : []);
    }
    foreach ($out as &$s) { if (in_array($s['id'], ['pages', 'all-pages'], true)) { $s['fields'] = array_merge($s['fields'], $more); $s['added'] = $added; } }
    unset($s);
    foreach ($ctx->plugins->list() as $p) {
      if ($p['id'] === 'views' || !in_array('views.source', $p['implements'] ?? [], true)) { continue; }
      $said = $ctx->contracts->call('views.source', 'describe', [], ['plugin' => $p['id']]);
      foreach (is_array($said['sources'] ?? null) ? $said['sources'] : [] as $s) {
        $id = $p['id'] . '.' . $this->text($s['id'] ?? null);
        $fields = [];
        foreach (is_array($s['fields'] ?? null) ? $s['fields'] : [] as $f) {
          $name = $this->text($f['name'] ?? null);
          $type = $this->text($f['type'] ?? null);
          if (!preg_match(self::NAME, $name) || !isset(self::OPS[$type]) || in_array($name, ['id', 'search'], true)) { continue; }
          $title = $this->text($f['title'] ?? null);
          $fields[] = ['name' => $name, 'title' => $title !== '' ? $title : $name, 'type' => $type] + (($f['show'] ?? null) === false ? ['show' => false] : []);
        }
        if (preg_match(self::SOURCE, $id) && in_array('title', array_column($fields, 'name'), true)) {
          $title = $this->text($s['title'] ?? null);
          $by = $this->text($said['title'] ?? null);
          $out[] = ['id' => $id, 'title' => $title !== '' ? $title : $id, 'fields' => $fields] + (($s['private'] ?? null) === true ? ['private' => true] : []) + ['plugin' => ['id' => $p['id'], 'title' => $by !== '' ? $by : $p['id']]];
        } else { $ctx->log->warn("{$p['id']} offers a source views can't read: it needs an id and fields with a title"); }
      }
    }
    foreach ($ctx->entities->views() as $e) {
      // glossaryTerm as part of a source's name: glossary-term
      $id = $e['plugin']['id'] . '.' . preg_replace_callback('/[A-Z]/', function ($m) { return '-' . strtolower($m[0]); }, $e['type']);
      // a plugin that answers for its records itself knows better than their fields do
      if ($e['plugin']['id'] === 'views' || in_array($id, array_column($out, 'id'), true)) { continue; }
      $out[] = ['id' => $id, 'title' => $e['title'], 'fields' => array_map(function ($f) { unset($f['from']); return $f; }, $e['fields'])] + (!empty($e['private']) ? ['private' => true] : []) + ['plugin' => $e['plugin'], 'entity' => ['type' => $e['type'], 'primaryKey' => $e['primaryKey'], 'from' => $e['fields']]];
    }
    return $out;
  }
  private function sourceOf($ctx, $id) {
    foreach ($this->sourcesOf($ctx) as $s) { if ($s['id'] === $id) { return $s; } }
    return null;
  }
  private function recordsOf($ctx, $source, $searching, $live, $wanted) {
    if (in_array($source['id'], ['pages', 'all-pages'], true)) { return $this->pageRecords($ctx, $searching, $source['id'] === 'pages', $wanted, $source['added']); }
    if ($source['id'] === 'reports') { return $this->totalRecords($ctx); }
    if ($source['id'] === 'regions') { return $this->regionRecords($ctx); }
    if ($source['id'] === 'templates') { return $this->templateRecords($ctx); }
    if ($source['id'] === 'views') { return $this->viewRecords($ctx); }
    if ($source['id'] === 'tags') { return $this->tagRecords($ctx); }
    if (in_array($source['id'], ['files', 'all-files'], true)) { return $this->fileRecords($ctx, $source['id'] === 'files'); }
    if (isset($source['entity'])) { return $this->entityRecords($ctx, $source['entity']); }
    $said = $ctx->contracts->call('views.source', 'records', ['source' => substr($source['id'], strlen($source['plugin']['id']) + 1), 'search' => $searching, 'live' => $live], ['plugin' => $source['plugin']['id']]);
    return array_values(array_filter(is_array($said['records'] ?? null) ? $said['records'] : [], function ($r) { return is_array($r) && $this->text($r['id'] ?? null) !== ''; }));
  }

  // ---- displays plugins offer ----
  /** Every display active plugins offer (views.display), but not those of a plugin being turned off. */
  private function displaysOf($ctx, $gone = '') {
    $out = [];
    foreach ($ctx->plugins->list() as $p) {
      if ($p['id'] === $gone || !in_array('views.display', $p['implements'] ?? [], true)) { continue; }
      $said = $ctx->contracts->call('views.display', 'describe', [], ['plugin' => $p['id']]);
      foreach (is_array($said['displays'] ?? null) ? $said['displays'] : [] as $d) {
        $id = $p['id'] . '.' . $this->text($d['id'] ?? null);
        $needs = is_array($d['needs'] ?? null) ? $d['needs'] : [];
        $known = array_filter($needs, function ($t) { return is_string($t) && isset(self::OPS[$t]); });
        if (!preg_match(self::SOURCE, $id) || !preg_match('/^[a-z][a-z0-9]*(-[a-z0-9]+)+$/D', $this->text($d['element'] ?? null)) || count($known) !== count($needs)) { $ctx->log->warn("{$p['id']} offers a display views can't use: it needs an id and an element"); continue; }
        $attributes = [];
        foreach (is_array($d['attributes'] ?? null) ? $d['attributes'] : [] as $name => $value) { if (preg_match('/^[a-z][a-z0-9-]*$/D', (string) $name) && is_string($value)) { $attributes[] = ['name' => $name, 'value' => $value]; } }
        $title = $this->text($d['title'] ?? null);
        $by = $this->text($said['title'] ?? null);
        $out[] = ['id' => $id, 'title' => $title !== '' ? $title : $id, 'element' => $d['element'], 'attributes' => $attributes, 'needs' => $needs, 'whole' => ($d['whole'] ?? null) === true, 'plugin' => ['id' => $p['id'], 'title' => $by !== '' ? $by : $p['id']]];
      }
    }
    return $out;
  }
  private function displayOf($ctx, $id, $gone = '') {
    foreach (str_contains($id, '.') ? $this->displaysOf($ctx, $gone) : [] as $d) { if ($d['id'] === $id) { return $d; } }
    return null;
  }
  /** The fields of a source a view may use: some are for private views only. */
  private function usableIn($view, $source) { return array_values(array_filter($source['fields'], function ($f) use ($view, $source) { return empty($f['private']) || $this->isHidden($view, $source); })); }
  /** The first field of a type that can be shown, or null. */
  private function firstOf($fields, $type) { foreach ($fields as $f) { if ($f['type'] === $type && ($f['show'] ?? true) !== false) { return $f; } } return null; }
  /** A type of field a display can't do without and the source has none to show of, or ''. */
  private function lacks($display, $fields) { foreach ($display['needs'] as $t) { if (!$this->firstOf($fields, $t)) { return $t; } } return ''; }
  /** The records nearest today by a date, in the order they were. */
  private function nearest($records, $field, $now, $most) {
    if (count($records) <= $most) { return $records; }
    $far = [];
    foreach ($records as $at => $r) {
      $v = $this->valuesOf($r[$field] ?? null)[0] ?? '';
      $t = $v === '' ? false : date_create_immutable($v, new DateTimeZone('UTC'));
      $far[] = ['at' => $at, 'd' => $t ? abs($t->getTimestamp() * 1000 + (int) $t->format('v') - $now) : INF];
    }
    usort($far, function ($a, $b) { return ($a['d'] <=> $b['d']) ?: ($a['at'] <=> $b['at']); });
    $kept = array_flip(array_column(array_slice($far, 0, $most), 'at'));
    return array_values(array_filter($records, function ($at) use ($kept) { return isset($kept[$at]); }, ARRAY_FILTER_USE_KEY));
  }

  // ---- filter, sort, cut ----
  private function valuesOf($v) {
    $out = [];
    foreach (is_array($v) ? $v : [$v] as $x) { if ((is_string($x) || is_int($x) || is_float($x)) && (string) $x !== '') { $out[] = (string) $x; } }
    return $out;
  }
  private function number($v) { return is_numeric($v) ? $v + 0 : null; }
  /** Whether a record passes one filter. A field the record does not have passes none but isNot. */
  private function passes($record, $filter, $type, $now) {
    $have = array_map([$this, 'lower'], $this->valuesOf($record[$filter['field']] ?? null));
    $op = $filter['op'];
    $value = $filter['value'];
    if ($op === 'is' || $op === 'isNot') {
      $found = false;
      if ($type === 'number') {
        foreach ($have as $h) { $found = $found || ($this->number($h) !== null && $this->number($h) == $this->number($value)); }
      } else {
        foreach (is_array($value) ? $value : ($type === 'tags' ? explode(',', $value) : [$value]) as $w) { $w = $this->lower(trim($w)); $found = $found || ($w !== '' && in_array($w, $have, true)); }
      }
      return $op === 'is' ? $found : !$found;
    }
    if ($op === 'empty') { return !$have; }
    if (!$have) { return false; }
    if ($op === 'contains') { foreach ($have as $h) { if (str_contains($h, $this->lower($value))) { return true; } } return false; }
    if ($op === 'after') { return strcmp(substr($have[0], 0, 10), $value) > 0; }
    if ($op === 'before') { return strcmp(substr($have[0], 0, 10), $value) < 0; }
    if ($op === 'lastDays') { $at = strtotime(strtoupper($have[0])); return $at !== false && $at * 1000 >= $now - (int) $value * self::DAY; }
    if ($op === 'olderThan') { $at = strtotime(strtoupper($have[0])); return $at !== false && $at * 1000 < $now - (int) $value * self::DAY; }
    if ($this->number($have[0]) === null) { return false; }
    return $op === 'more' ? $this->number($have[0]) > $this->number($value) : $this->number($have[0]) < $this->number($value);
  }
  /** Whether only people who can edit the site may see what a view shows: it says so, or what it reads is private. */
  private function isHidden($view, $source) { return ($view['private'] ?? false) === true || ($source['private'] ?? false) === true; }
  /**
   * How many records have each value of a field: a date counts by its month, newest first, anything else by how many.
   * A record without the field counts under '', last, when $rest is asked for.
   */
  private function tally($records, $field, $type, $rest) {
    $counts = [];
    $none = 0;
    foreach ($records as $r) {
      $values = array_unique(array_map(function ($v) use ($type) { return $type === 'date' ? substr($v, 0, 7) : $v; }, $this->valuesOf($r[$field] ?? null)));
      if (!$values) { $none++; }
      foreach ($values as $v) { $counts[$v] = ($counts[$v] ?? 0) + 1; }
    }
    $all = [];
    // a value that is a number is an integer key here
    foreach ($counts as $value => $count) { $all[] = ['value' => (string) $value, 'count' => $count]; }
    usort($all, function ($a, $b) use ($type) {
      if ($type === 'date') { return strcmp($b['value'], $a['value']); }
      return ($b['count'] <=> $a['count']) ?: strcmp($this->lower($a['value']), $this->lower($b['value'])) ?: strcmp($a['value'], $b['value']);
    });
    return array_merge(array_slice($all, 0, self::MAX_VALUES), $rest && $none ? [['value' => '', 'count' => $none]] : []);
  }
  /** A page as a view about it needs it, or null. Security: a page visitors can't open is as good as missing to them, or its tags would show. */
  private function pageHere($ctx, $id) {
    $page = $id !== '' ? $ctx->entities->get('page', $id) : null;
    if (!$page) { return null; }
    return $this->isEditor($ctx->user) || in_array($page['id'], array_column($ctx->entities->list('page', ['listed' => true]), 'id'), true) ? $page : null;
  }
  /** The filters with "this page" written out as the page, or as its tags. */
  private function boundTo($page, $filters, $types) {
    return array_map(function ($f) use ($page, $types) { return $f['value'] === self::THIS_PAGE ? ['value' => ($types[$f['field']] ?? '') === 'tags' ? $this->tagsOf($page) : $page['id']] + $f : $f; }, $filters);
  }
  /**
   * For a static copy, which records each page shows of a view about the page it is on: their places in the records. A
   * page is only held against the records that name it or one of its tags, not against every one.
   */
  private function perPage($pages, $records, $filters, $types, $now, $most) {
    $own = array_values(array_filter($filters, function ($f) { return $f['value'] === self::THIS_PAGE; }));
    $by = null;
    foreach ($own as $f) { if ($f['op'] === 'is') { $by = $f; break; } }
    $places = [];
    if ($by) { foreach ($records as $at => $r) { foreach (array_unique(array_map([$this, 'lower'], $this->valuesOf($r[$by['field']] ?? null))) as $v) { $places[$v][] = $at; } } }
    $out = [];
    foreach ($pages as $page) {
      $bound = $this->boundTo($page, $own, $types);
      $near = array_keys($records);
      if ($by) {
        $near = [];
        foreach ($types[$by['field']] === 'tags' ? $this->tagsOf($page) : [$page['id']] as $v) { array_push($near, ...($places[$this->lower($v)] ?? [])); }
        $near = array_values(array_unique($near));
        sort($near);
      }
      $found = [];
      foreach ($near as $at) {
        if (count($found) >= $most) { break; }
        $all = true;
        foreach ($bound as $f) { $all = $all && $this->passes($records[$at], $f, $types[$f['field']], $now); }
        if ($all) { $found[] = $at; }
      }
      if ($found) { $out[$page['id']] = $found; }
    }
    return (object) $out;
  }
  /**
   * What a view shows: everything a page needs to draw it, and nothing a visitor may not see. In $more, `page` is the
   * page it is on, `pick` what a visitor filters by and `offset` how many they have; `still` is for a file a static copy
   * reads.
   */
  private function run($ctx, $view, $source, $q = '', $live = true, $most = 0, $gone = '', $more = []) {
    $still = !empty($more['still']);
    $words = $view['search'] ? preg_split('/\s+/u', $this->cut($this->lower($q), 200), -1, PREG_SPLIT_NO_EMPTY) : [];
    // Security (private fields): in a public view they are as good as missing, so a filter on one matches nothing
    $usable = $this->usableIn($view, $source);
    $types = array_column($usable, 'type', 'name');
    $wanted = array_merge($view['fields'], array_column($view['filters'], 'field'), [preg_replace('/^-/', '', $view['sort'])]);
    $records = $this->recordsOf($ctx, $source, count($words) > 0, $live, $wanted);
    $now = $ctx->now();
    $here = $this->isHere($view);
    $on = $here && !$still ? $this->pageHere($ctx, $more['page'] ?? '') : null;
    if ($here && !$still && !$on) { $records = []; }
    $filters = $on ? $this->boundTo($on, $view['filters'], $types) : array_filter($view['filters'], function ($f) { return $f['value'] !== self::THIS_PAGE; });
    $records = array_values(array_filter($records, function ($r) use ($filters, $types, $now) {
      foreach ($filters as $f) { if (!isset($types[$f['field']]) || !$this->passes($r, $f, $types[$f['field']], $now)) { return false; } }
      return true;
    }));
    // what visitors can choose from is everything the view has, whatever they chose already
    $offered = array_values(array_filter($usable, function ($f) use ($view) { return in_array($f['name'], $view['visitorFilters'] ?? [], true); }));
    $choices = array_map(function ($f) use ($records, $here, $still) { return ['name' => $f['name'], 'title' => $f['title'], 'values' => $here && $still ? [] : $this->tally($records, $f['name'], $f['type'], false)]; }, $offered);
    foreach ($offered as $f) {
      $chosen = $this->lower($this->cut($this->text($more['pick'][$f['name']] ?? null), 500));
      if ($chosen === '') { continue; }
      $records = array_values(array_filter($records, function ($r) use ($f, $chosen) {
        foreach ($this->valuesOf($r[$f['name']] ?? null) as $v) { if (trim($this->lower($v)) === $chosen) { return true; } }
        return false;
      }));
    }
    if ($words) {
      $searched = array_column(array_filter($usable, function ($f) { return ($f['show'] ?? true) !== false && in_array($f['type'], ['text', 'tags'], true); }), 'name');
      $records = array_values(array_filter($records, function ($r) use ($searched, $words) {
        $hay = [];
        foreach ($searched as $f) { array_push($hay, ...$this->valuesOf($r[$f] ?? null)); }
        $hay = $this->lower(implode(' ', array_merge($hay, [$this->text($r['search'] ?? null)])));
        foreach ($words as $w) { if (!str_contains($hay, $w)) { return false; } }
        return true;
      }));
    }
    $by = preg_replace('/^-/', '', $view['sort']);
    if (isset($types[$by])) {
      $down = str_starts_with($view['sort'], '-') ? -1 : 1;
      $key = function ($r) use ($by, $types) { $v = $this->valuesOf($r[$by] ?? null)[0] ?? null; return $v === null ? null : ($types[$by] === 'number' ? $this->number($v) : $this->lower($v)); };
      // a record without the field goes last either way
      $keyed = array_map(function ($r) use ($key) { return ['r' => $r, 'k' => $key($r)]; }, $records);
      usort($keyed, function ($a, $b) use ($down) {
        if ($a['k'] === null || $b['k'] === null) { return ($a['k'] === null ? 1 : 0) - ($b['k'] === null ? 1 : 0); }
        return $down * (is_string($a['k']) ? strcmp($a['k'], $b['k']) : $a['k'] <=> $b['k']);
      });
      $records = array_column($keyed, 'r');
    }
    // a plugin's display that is not there, or that this source can't feed, is a list
    $found = $this->displayOf($ctx, $view['display'], $gone);
    $own = $found && $this->lacks($found, $usable) === '' ? $found : null;
    // what it can't do without goes with it, chosen or not
    $needed = [];
    $isChosen = function ($f) use ($view) { return ($f['show'] ?? true) !== false && ($view['fields'] ? in_array($f['name'], $view['fields'], true) : empty($f['extra'])); };
    $chosen = array_filter($usable, $isChosen);
    // a calendar and a tree have an order of their own
    $group = null;
    foreach (!$own && $view['display'] !== 'tree' ? $usable : [] as $f) { if ($f['name'] === ($view['group'] ?? '')) { $group = $f; } }
    foreach ($own ? $own['needs'] : [] as $t) { if (!$this->firstOf($chosen, $t)) { $needed[] = $this->firstOf($usable, $t)['name']; } }
    // Security (fields): only what the source says it shows is sent, whatever else its records carry
    $shown = array_values(array_filter($usable, function ($f) use ($view, $needed, $isChosen) {
      if (in_array($f['name'], $needed, true)) { return true; }
      if ($view['display'] === 'tree' && in_array($f['name'], ['parent', 'order'], true)) { return true; }
      if ($view['display'] === 'downloads' && in_array($f['name'], ['kind', 'size'], true)) { return true; }
      return (($f['show'] ?? true) !== false && ($f['name'] === 'title' || $f['type'] === 'link')) || $isChosen($f);
    }));
    // what it is grouped or filtered by goes too, marked as not to be shown when nobody chose it
    $names = array_column($shown, 'name');
    $asked = array_merge(array_column($offered, 'name'), $group ? [$group['name']] : []);
    $quiet = array_values(array_filter($usable, function ($f) use ($names, $asked) { return in_array($f['name'], $asked, true) && !in_array($f['name'], $names, true); }));
    $shown = array_merge($shown, $quiet);
    $quiet = array_column($quiet, 'name');
    $send = function ($r) use ($shown) {
      $out = ['id' => $this->text($r['id'])];
      foreach ($shown as $f) {
        $values = $this->valuesOf($r[$f['name']] ?? null);
        if ($f['type'] === 'tags') { $out[$f['name']] = $values; }
        elseif ($f['type'] === 'number') { $out[$f['name']] = $values ? $this->number($values[0]) : null; }
        // Security (links): http, https or an address in the site; never javascript: or data:
        elseif (in_array($f['type'], ['link', 'image'], true)) { $out[$f['name']] = $values && !preg_match('/^(?!https?:)[a-z][a-z0-9+.-]*:/i', $values[0]) ? $values[0] : ''; }
        else { $out[$f['name']] = implode(', ', $values); }
      }
      return $out;
    };
    $total = count($records);
    $whole = $own && $own['whole'];
    $limit = $whole ? self::MAX_SEARCHABLE : $view['limit'];
    $groups = $group ? $this->tally($records, $group['name'], $group['type'], true) : null;
    if ($here && $still) { $records = array_slice($records, 0, self::MAX_KEPT); }
    $paging = !empty($view['paging']) && !$whole;
    $pages = $here && $still ? $this->perPage($ctx->entities->list('page', ['listed' => true]), $records, $view['filters'], $types, $now, $whole || $view['search'] || !empty($view['paging']) || $offered ? self::MAX_SEARCHABLE : $limit) : null;
    if ($whole && !$most && $pages === null) { $records = $this->nearest($records, $this->firstOf($shown, 'date')['name'] ?? '', $now, $limit); }
    return [
      'view' => ['uuid' => $view['uuid'], 'title' => $view['title'], 'description' => $view['description'], 'display' => $own || !str_contains($view['display'], '.') ? $view['display'] : 'list'] + ($own ? ['element' => ['tag' => $own['element'], 'attributes' => $own['attributes']]] : []) + ['search' => $view['search'], 'limit' => $limit] + ($this->isHidden($view, $source) ? ['private' => true] : []) + ($group ? ['group' => $group['name']] : []) + ($paging ? ['paging' => true] : []) + ($here ? ['here' => true] : []),
      'fields' => array_map(function ($f) use ($quiet) { return ['name' => $f['name'], 'title' => $f['title'], 'type' => $f['type']] + (in_array($f['name'], $quiet, true) ? ['show' => false] : []); }, $shown),
      'total' => $total,
    ] + ($offered ? ['choices' => $choices] : []) + ($groups !== null ? ['groups' => $groups] : []) + [
      'records' => array_map($send, $pages !== null ? $records : array_slice($records, $paging ? ($more['offset'] ?? 0) : 0, $most ?: $limit)),
    ] + ($pages !== null ? ['pages' => $pages] : []);
  }

  // ---- views by uuid ----
  // Security (private views): a site's own files are public, and a private view's title and filters can name people, so it
  // is an entity of its own kept outside the site folder
  private function kindOf($private) { return $private ? 'privateView' : 'view'; }
  /** Every view there is, stored and shipped, each once: one being moved is in both places for a moment. */
  private function allViews($ctx) {
    $hidden = array_values($ctx->entities->list('privateView'));
    $moved = array_column($hidden, 'uuid');
    return array_merge($hidden, array_values(array_filter($ctx->entities->list('view'), function ($v) use ($moved) { return !in_array($v['uuid'] ?? null, $moved, true); })));
  }
  /** The view with this uuid, stored or shipped, or null. A shipped one that is not valid is as good as missing. */
  private function find($ctx, $id) {
    $uuid = $this->lower($this->text($id));
    $record = preg_match(self::UUID, $uuid) ? ($ctx->entities->get('privateView', $uuid) ?: $ctx->entities->get('view', $uuid)) : null;
    if (!$record) { return null; }
    $c = $this->checked($record);
    if (!$c['view']) { $ctx->log->warn("view $uuid is left out: {$c['message']}"); return null; }
    return !empty($record['shipped']) ? $c['view'] + ['shipped' => $record['shipped']] : $c['view'];
  }
  private function isPrivate($ctx) { $site = $ctx->entities->get('site') ?: []; return in_array($site['metadata']['site']['settings']['private'] ?? null, [true, 'true'], true); }
  private function answer($r) {
    if (!empty($r['veto'])) { return $this->bad($r['veto']['status'] ?? 409, $r['veto']['message']); }
    return !empty($r['conflict']) ? $this->bad(409, 'Someone else changed this view; open it again') : ['view' => $this->checked($r['record'])['view']];
  }
  /** Why a view can't be shown the way it says, or ''. One whose display went away keeps it, and can still be changed. */
  private function misshown($ctx, $view, $source, $before) {
    if (!str_contains($view['display'], '.')) { return ''; }
    $display = $this->displayOf($ctx, $view['display']);
    if (!$display) { return $view['display'] === $before ? '' : 'That display is not available; turn on the plugin that offers it'; }
    $type = $this->lacks($display, $this->usableIn($view, $source));
    return $type !== '' ? "{$display['title']} needs a field of type $type, and {$source['title']} has none" : '';
  }
  /** Save what a request sent on top of what is there, once its source can answer it. */
  private function save($ctx, $base, $body) {
    $sent = is_array($body) ? $body : [];
    $next = $base;
    foreach (['title', 'description', 'source', 'filters', 'sort', 'limit', 'fields', 'display', 'search', 'private', 'download', 'feed', 'group', 'visitorFilters', 'paging'] as $k) { if (array_key_exists($k, $sent)) { $next[$k] = $sent[$k]; } }
    $c = $this->checked($next);
    if (!$c['view']) { return $this->bad(422, $c['message']); }
    $view = $c['view'];
    $source = $this->sourceOf($ctx, $view['source']);
    if (!$source) { return $this->bad(422, 'That source is not available; turn on the plugin that offers it'); }
    $wrong = $this->misfit($view, $source) ?: $this->misshown($ctx, $view, $source, $base['display'] ?? '');
    if ($wrong !== '') { return $this->bad(422, $wrong); }
    unset($view['sourcePlugin']);
    if ($source['plugin']) { $view['sourcePlugin'] = $source['plugin']; }
    if (!empty($source['private'])) { $view['private'] = true; }
    // Security (feeds): nothing private has a public address
    if (!empty($view['private'])) { unset($view['feed']); }
    $said = $this->answer($ctx->entities->save($this->kindOf(!empty($view['private'])), $view));
    // it changed sides: the copy where it was goes, and with it the file a static copy reads
    $other = $this->kindOf(empty($view['private']));
    $left = isset($said['view']) ? $ctx->entities->get($other, $view['uuid']) : null;
    if ($left && empty($left['shipped'])) { $ctx->entities->delete($other, $view['uuid']); }
    return $said;
  }
  /** The uuids a page's or region's content embeds. */
  private function embedded($content) {
    if (!str_contains((string) $content, '<site-view') || !preg_match_all('/\sview=["\']?([0-9a-fA-F]{8}-[0-9a-fA-F-]{27})/', (string) $content, $m)) { return []; }
    return array_map([$this, 'lower'], $m[1]);
  }
  private function uuid() {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
  }

  // ---- feeds: a view's records at an address anyone can read, the same on a live site and in a static copy ----
  // what is left at the address of a feed that is no more: still RSS, so a reader sees no error, and says nothing of what it was
  const NO_RSS = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<rss version=\"2.0\">\n  <channel>\n    <title/>\n    <link/>\n    <description/>\n  </channel>\n</rss>\n";
  private function hasUrl($ctx) { return ($ctx->site['hasUrl'] ?? true) !== false; }
  /** What a feed can be read as. RSS is read away from the site, so it needs the site's own address for its links. */
  private function feedTypes($ctx) { return $this->hasUrl($ctx) ? ['rss', 'csv', 'json'] : ['csv', 'json']; }
  private function feedFile($uuid, $type) { return "views-$uuid." . ($type === 'rss' ? 'xml' : $type); }
  // XML has no way to write control characters
  private function xml($v) { return str_replace(['&', '<', '>', '"', "'"], ['&amp;', '&lt;', '&gt;', '&quot;', '&apos;'], preg_replace('/[\x{0}-\x{8}\x{b}\x{c}\x{e}-\x{1f}\x{fffe}\x{ffff}]/u', '', (string) $v) ?? ''); }
  /** A link as a whole address, when the site's own is known. */
  private function whole($ctx, $link) { return !$link || preg_match('#^(https?:)?//#i', $link) || !$this->hasUrl($ctx) ? $link : $ctx->site['url'] . ltrim($link, '/'); }
  private function showing($fields) { return array_values(array_filter($fields, function ($f) { return ($f['show'] ?? true) !== false; })); }
  /** Records as a spreadsheet, its columns named the way people see them. */
  private function sheet($fields, $records) {
    $fields = $this->showing($fields);
    $out = $this->row(array_column($fields, 'title'));
    foreach ($records as $r) { $out .= $this->row(array_map(function ($f) use ($r) { return $r[$f['name']]; }, $fields)); }
    return $out;
  }
  /** A date for reading: the day, and the hour when there is one. */
  private function said($v) { return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) || substr($v, 11, 8) === '00:00:00' ? substr($v, 0, 10) : substr($v, 0, 10) . ' ' . substr($v, 11, 5) . ' UTC'; }
  private function rss($ctx, $view, $fields, $records) {
    $of = function ($type) use ($fields) { return array_column(array_filter($fields, function ($f) use ($type) { return $f['type'] === $type; }), 'name'); };
    // the date it is sorted by says when something is from; else its first
    $by = preg_replace('/^-/', '', $view['sort']);
    $date = in_array($by, $of('date'), true) ? $by : ($of('date')[0] ?? null);
    $link = $of('link')[0] ?? null;
    $facts = array_filter($fields, function ($f) use ($date) { return in_array($f['type'], ['text', 'number', 'date'], true) && !in_array($f['name'], ['title', 'description', $date], true); });
    $items = '';
    foreach ($records as $r) {
      $t = $date !== null && $r[$date] !== '' ? date_create_immutable($r[$date], new DateTimeZone('UTC')) : false;
      // readers hold back or drop what is dated ahead, such as an event to come: its date is said in words
      $past = $t && $t->getTimestamp() * 1000 + (int) $t->format('v') <= $ctx->now();
      $ahead = $date !== null && !$past ? array_filter($fields, function ($f) use ($date) { return $f['name'] === $date; }) : [];
      $about = [$r['description'] ?? ''];
      foreach (array_merge($ahead, $facts) as $f) { $v = $r[$f['name']]; if ($v !== null && $v !== '') { $about[] = "{$f['title']}: " . ($f['type'] === 'date' ? $this->said($v) : (is_float($v) ? json_encode($v) : $v)); } }
      $about = implode(" \u{b7} ", array_filter($about, function ($x) { return $x !== ''; }));
      $to = $link !== null ? $this->whole($ctx, $r[$link]) : '';
      $items .= "    <item>\n      <title>" . $this->xml($r['title']) . "</title>\n" . ($to ? '      <link>' . $this->xml($to) . "</link>\n" : '') . '      <description>' . $this->xml($about) . "</description>\n";
      foreach ($of('tags') as $n) { foreach ($r[$n] as $tag) { $items .= '      <category>' . $this->xml($tag) . "</category>\n"; } }
      $items .= '      <guid isPermaLink="false">' . $this->xml("{$view['uuid']}/{$r['id']}") . "</guid>\n" . ($past ? '      <pubDate>' . gmdate('D, d M Y H:i:s', $t->getTimestamp()) . " GMT</pubDate>\n" : '') . "    </item>\n";
    }
    return "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<rss xmlns:atom=\"http://www.w3.org/2005/Atom\" version=\"2.0\">\n  <channel>\n    <title>" . $this->xml($view['title']) . "</title>\n    <link>" . $this->xml($ctx->site['url']) . "</link>\n    <description>" . $this->xml($view['description'] !== '' ? $view['description'] : $view['title']) . "</description>\n    <generator>HAXcms</generator>\n    <atom:link href=\"" . $this->xml($ctx->site['url'] . $this->feedFile($view['uuid'], 'rss')) . "\" rel=\"self\" type=\"application/rss+xml\"/>\n{$items}  </channel>\n</rss>\n";
  }
  /** Write a view's feed from what it shows, as many records as it lists on a page. */
  private function putFeed($ctx, $view, $results) {
    $fields = $this->showing($results['fields']);
    $records = array_slice($results['records'], 0, $results['view']['limit']);
    $named = array_map(function ($r) use ($ctx, $fields) {
      foreach ($fields as $f) { if (in_array($f['type'], ['link', 'image'], true)) { $r[$f['name']] = $this->whole($ctx, $r[$f['name']]); } }
      return $r;
    }, $records);
    $this->write($ctx, $this->feedFile($view['uuid'], 'csv'), $this->sheet($fields, $named));
    $this->write($ctx, $this->feedFile($view['uuid'], 'rss'), $this->hasUrl($ctx) ? $this->rss($ctx, $view, $fields, $records) : self::NO_RSS);
  }

  // ---- files a static copy reads ----
  /**
   * Write the results of every view a page or region shows or that is a feed, and empty the files of one that is neither
   * any more. $gone is a
   * plugin being turned off: it still answers while its hooks run, and its views and sources are already left out.
   */
  private function writeFiles($ctx, $gone = '') {
    $kept = $ctx->storage->read('files');
    $before = array_values(array_filter(is_array($kept) ? $kept : [], function ($u) { return is_string($u) && preg_match(self::UUID, $u); }));
    $now = [];
    $fed = [];
    // a private site's pages are not for everyone, so neither is a list of them
    if (!$this->isPrivate($ctx)) {
      $used = [];
      foreach (array_merge(array_values($ctx->entities->list('page')), array_values($ctx->entities->list('region'))) as $p) { array_push($used, ...$this->embedded($p['content'] ?? '')); }
      foreach ($ctx->entities->list('view') as $v) { if (($v['feed'] ?? null) === true) { $used[] = $this->lower($this->text($v['uuid'] ?? null)); } }
      $used = array_values(array_unique($used));
      sort($used, SORT_STRING);
      $sources = $used ? array_column($this->sourcesOf($ctx), null, 'id') : [];
      foreach ($used as $uuid) {
        $view = $this->find($ctx, $uuid);
        $source = $view ? ($sources[$view['source']] ?? null) : null;
        if (!$source || $this->isHidden($view, $source) || ($gone !== '' && in_array($gone, [$view['shipped']['plugin'] ?? null, $source['plugin']['id'] ?? null], true))) { continue; }
        $results = $this->run($ctx, $view, $source, '', false, $view['search'] || !empty($view['paging']) || !empty($view['visitorFilters']) ? self::MAX_SEARCHABLE : 0, $gone, ['still' => true]);
        // whoever reads the data somewhere else is told what its links are relative to
        $this->put($ctx, $uuid, $results + (!empty($view['feed']) && $this->hasUrl($ctx) ? ['site' => $ctx->site['url']] : []));
        $now[] = $uuid;
        if (empty($view['feed'])) { continue; }
        $this->putFeed($ctx, $view, $results);
        $fed[] = $uuid;
      }
    }
    foreach ($before as $uuid) { if (!in_array($uuid, $now, true)) { $this->put($ctx, $uuid, (object) []); } }
    $next = array_values(array_unique(array_merge($now, $before)));
    sort($next, SORT_STRING);
    if ($next !== $before) { $ctx->storage->write('files', $next); }
    $were = $ctx->storage->read('feeds');
    $old = array_values(array_filter(is_array($were) ? $were : [], function ($u) { return is_string($u) && preg_match(self::UUID, $u); }));
    foreach ($old as $uuid) { if (!in_array($uuid, $fed, true)) { $this->write($ctx, $this->feedFile($uuid, 'csv'), ''); $this->write($ctx, $this->feedFile($uuid, 'rss'), self::NO_RSS); } }
    $all = array_values(array_unique(array_merge($fed, $old)));
    sort($all, SORT_STRING);
    if ($all !== $old) { $ctx->storage->write('feeds', $all); }
    return count($now);
  }
  private function put($ctx, $uuid, $results) {
    $this->write($ctx, "views-$uuid.json", json_encode($results, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
  }
  private function write($ctx, $file, $content) {
    if ($ctx->files->readManaged($file) !== $content) { $ctx->files->writeManaged($file, $content); }
  }
  /** The page a view is on, what a visitor filters by ({ field: value } as JSON) and how many records they have. Anything else is no choice at all. */
  private function asked($query) {
    $pick = json_decode($this->cut($this->text($query['pick'] ?? null), 4000), true);
    $offset = $this->text($query['offset'] ?? null);
    return ['page' => $this->text($query['page'] ?? null), 'pick' => is_array($pick) ? $pick : [], 'offset' => preg_match('/^\d{1,6}$/D', $offset) ? (int) $offset : 0];
  }
  /** One row of a spreadsheet. A cell that starts like a formula is kept from being one. */
  private function row($cells) {
    return implode(',', array_map(function ($c) {
      $v = is_array($c) ? implode(', ', $c) : (is_float($c) ? json_encode($c) : (string) $c);
      if (preg_match('/^[=+\-@\t\r]/', $v) && !preg_match('/^-?\d{1,15}(\.\d{1,6})?$/D', $v)) { $v = "'$v"; }
      return preg_match('/[",\r\n]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
    }, $cells)) . "\r\n";
  }
  /**
   * entity.after.*: the files follow a change to a view, or to a record of an entity views can use. Records saved
   * together in a bulk transaction only leave a mark, so a hundred of them write the files once, when the work is done.
   */
  private function follow($ctx) {
    if (!empty($ctx->transaction['marks']['viewsFiles'])) { return; }
    if ($ctx->entityType !== 'view' && !in_array($ctx->entityType, array_column($ctx->entities->views(), 'type'), true)) { return; }
    if (!empty($ctx->transaction['bulk'])) { $ctx->transaction['marks']['viewsFiles'] = true; } else { $this->writeFiles($ctx); }
  }
  /** entity.before.*: any writer's view is held to the same rules. */
  private function guard($ctx) {
    $c = $this->checked($ctx->subject);
    return $c['view'] ? array_merge($ctx->subject, $c['view']) : $ctx->veto($c['message'], 422);
  }

  /**
   * Implements operation viewsList.
   *
   * Every view the site can show, by title: its own and those active plugins ship (marked shipped), each saying whether its source is there, and the sources with their fields for the builder.
   *
   * @param object $ctx
   * @return array  { views, sources, displays, pluginDisplays, feeds }
   */
  public function viewsList($ctx) {
    $sources = $this->sourcesOf($ctx);
    $byId = array_column($sources, null, 'id');
    $views = [];
    foreach ($this->allViews($ctx) as $r) {
      $view = $this->checked($r)['view'];
      if (!$view) { continue; }
      $source = $byId[$view['source']] ?? null;
      $views[] = $view + ($source && $this->isHidden($view, $source) ? ['private' => true] : []) + (!empty($r['shipped']) ? ['shipped' => $r['shipped']] : []) + ['available' => (bool) $source];
    }
    usort($views, function ($a, $b) { return strcmp($this->lower($a['title']), $this->lower($b['title'])) ?: strcmp($a['uuid'], $b['uuid']); });
    // how an entity's records are read is the server's business
    return ['views' => $views, 'sources' => array_map(function ($s) { unset($s['entity'], $s['added']); return $s; }, $sources), 'displays' => self::DISPLAYS, 'pluginDisplays' => array_map(function ($d) { return ['id' => $d['id'], 'title' => $d['title'], 'needs' => $d['needs'], 'whole' => $d['whole'], 'plugin' => $d['plugin']]; }, $this->displaysOf($ctx)), 'feeds' => $this->feedTypes($ctx)];
  }
  /**
   * Implements operation viewsGet.
   *
   * One view, and the pages that show it, so someone about to change or delete it knows where it is used.
   *
   * @param object $ctx
   * @param array $req  params.id
   * @return array  { view, pages: [{ id, title }] }, or a 404
   */
  public function viewsGet($ctx, $req) {
    $view = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$view) { return $this->bad(404, 'No such view'); }
    $pages = [];
    foreach ($ctx->entities->list('page') as $p) {
      if (in_array($view['uuid'], $this->embedded($p['content'] ?? ''), true)) { $title = $this->text($p['title'] ?? null); $pages[] = ['id' => $p['id'], 'title' => $title !== '' ? $title : $p['id']]; }
    }
    return ['view' => $view, 'pages' => $pages];
  }
  /**
   * Implements operation viewsCreate.
   *
   * Saves a new view after checking it against its source.
   *
   * @param object $ctx
   * @param array $req  body: the view
   * @return array  { view }, or a 422 saying what is wrong
   */
  public function viewsCreate($ctx, $req) {
    if (count($this->allViews($ctx)) >= self::MAX_VIEWS) { return $this->bad(422, 'A site keeps at most ' . self::MAX_VIEWS . ' views'); }
    return $this->save($ctx, ['uuid' => $this->uuid()], $req['body'] ?? []);
  }
  /**
   * Implements operation viewsUpdate.
   *
   * Changes one of the site's own views; every page that shows it follows. A shipped view is refused.
   *
   * @param object $ctx
   * @param array $req  params.id; body: the fields that change
   * @return array  { view }, a 404, a 409 for a shipped view or a 422
   */
  public function viewsUpdate($ctx, $req) {
    $view = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$view) { return $this->bad(404, 'No such view'); }
    if (!empty($view['shipped'])) { return $this->bad(409, "This view comes with {$view['shipped']['title']} and is read-only; make a copy to change it"); }
    return $this->save($ctx, $view, $req['body'] ?? []);
  }
  /**
   * Implements operation viewsDelete.
   *
   * Deletes one of the site's own views. Pages that show it then show visitors nothing in its place.
   *
   * @param object $ctx
   * @param array $req  params.id
   * @return array  { deleted }, a 404 or a 409 for a shipped view
   */
  public function viewsDelete($ctx, $req) {
    $view = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$view) { return $this->bad(404, 'No such view'); }
    if (!empty($view['shipped'])) { return $this->bad(409, "This view comes with {$view['shipped']['title']} and is read-only"); }
    $r = $ctx->entities->delete($this->kindOf(!empty($view['private'])), $view['uuid']);
    return is_array($r) && !empty($r['veto']) ? $this->bad($r['veto']['status'] ?? 409, $r['veto']['message']) : ['deleted' => $view['uuid']];
  }
  /**
   * Implements operation viewsCopy.
   *
   * Saves a view's settings under a new uuid as the site's own, which is how a shipped view is changed.
   *
   * @param object $ctx
   * @param array $req  params.id; body.title: its name, else the original's with (copy)
   * @return array  { view }, or a 404
   */
  public function viewsCopy($ctx, $req) {
    $view = $this->find($ctx, $req['params']['id'] ?? '');
    if (!$view) { return $this->bad(404, 'No such view'); }
    unset($view['shipped']);
    $title = $this->text($req['body']['title'] ?? null);
    return $this->save($ctx, array_merge($view, ['uuid' => $this->uuid(), 'title' => $title !== '' ? $title : $this->cut($view['title'], 190) . ' (copy)']), []);
  }
  /**
   * Implements operation viewsResults.
   *
   * What a page shows for a view. Whoever asks gets what a visitor may see, so a page looks the same to its author. A private view answers only people who can edit the site, a private site only someone signed in; to anyone else both are the same 404 as a view that is not there, which names no plugin.
   *
   * @param object $ctx
   * @param array $req  params.id; query.q: words to search for, when the view has a search box; page: the page it is on; pick: what a visitor filters by, as JSON; offset: how many they have
   * @return array  { view, fields, total, records }, or a 404
   */
  public function viewsResults($ctx, $req) {
    $view = !$ctx->user && $this->isPrivate($ctx) ? null : $this->find($ctx, $req['params']['id'] ?? '');
    $source = $view ? $this->sourceOf($ctx, $view['source']) : null;
    if (!$source || ($this->isHidden($view, $source) && !$this->isEditor($ctx->user))) { return $this->bad(404, 'Nothing to show'); }
    $results = $this->run($ctx, $view, $source, $this->text($req['query']['q'] ?? null), true, 0, '', $this->asked($req['query'] ?? []));
    // Security (private views): a browser, or anything in between, keeps no copy
    return $this->isHidden($view, $source) ? ['status' => 200, 'headers' => ['cache-control' => 'private, no-store'], 'body' => $results] : $results;
  }
  /**
   * Implements operation viewsDownload.
   *
   * Everything a view matches as a spreadsheet (CSV), however many it shows on a page, when the view allows it. For people who can edit the site.
   *
   * @param object $ctx
   * @param array $req  params.id
   * @return array  { name, type, content }, a 403, a 404, or a 409 when the view does not allow it
   */
  public function viewsDownload($ctx, $req) {
    if (!$this->isEditor($ctx->user)) { return $this->bad(403, 'Only site editors can download a view'); }
    $view = $this->find($ctx, $req['params']['id'] ?? '');
    $source = $view ? $this->sourceOf($ctx, $view['source']) : null;
    if (!$source) { return $this->bad(404, 'Nothing to show'); }
    if (empty($view['download'])) { return $this->bad(409, 'This view is not set to be downloaded'); }
    $view['filters'] = array_values(array_filter($view['filters'], function ($f) { return $f['value'] !== self::THIS_PAGE; }));
    $results = $this->run($ctx, ['paging' => false] + $view, $source, '', true, PHP_INT_MAX);
    $content = $this->sheet($results['fields'], $results['records']);
    $name = trim(preg_replace('/[^a-z0-9]+/', '-', $this->lower($view['title'])), '-') ?: 'view';
    return ['status' => 200, 'headers' => ['cache-control' => 'private, no-store'], 'body' => ['name' => "$name.csv", 'type' => 'text/csv', 'content' => $content]];
  }
  /**
   * Implements operation viewsMissing.
   *
   * Why a page shows nothing for a view, so someone editing it can be told: the plugin that ships it or its source is off, or it was deleted.
   *
   * @param object $ctx
   * @param array $req  params.id
   * @return array  { reason: none | plugin | deleted, plugin?: { id, title } }
   */
  public function viewsMissing($ctx, $req) {
    $view = $this->find($ctx, $req['params']['id'] ?? '');
    if ($view) {
      if ($this->sourceOf($ctx, $view['source'])) { return ['reason' => 'none']; }
      $id = explode('.', $view['source'])[0];
      return ['reason' => 'plugin', 'plugin' => $view['sourcePlugin'] ?? ['id' => $id, 'title' => ($view['shipped']['plugin'] ?? '') === $id ? $view['shipped']['title'] : $id]];
    }
    $by = $ctx->entities->shippedBy('view', $this->lower($this->text($req['params']['id'] ?? '')));
    return $by ? ['reason' => 'plugin', 'plugin' => ['id' => $by['plugin'], 'title' => $by['title']]] : ['reason' => 'deleted'];
  }
  /**
   * Implements operation viewsPreview.
   *
   * Runs a view that is not saved, for the builder's live preview. The records are what a visitor would see.
   *
   * @param object $ctx
   * @param array $req  body: the view
   * @return array  as viewsResults, or a 422 saying what is wrong
   */
  public function viewsPreview($ctx, $req) {
    $body = is_array($req['body'] ?? null) ? $req['body'] : [];
    $c = $this->checked(array_merge($body, $this->text($body['title'] ?? null) !== '' ? [] : ['title' => 'Preview']));
    if (!$c['view']) { return $this->bad(422, $c['message']); }
    $source = $this->sourceOf($ctx, $c['view']['source']);
    if (!$source) { return $this->bad(422, 'That source is not available; turn on the plugin that offers it'); }
    $wrong = $this->misfit($c['view'], $source) ?: $this->misshown($ctx, $c['view'], $source, $c['view']['display']);
    return $wrong !== '' ? $this->bad(422, $wrong) : $this->run($ctx, $c['view'], $source, '', true, 0, '', ['page' => $this->text($body['page'] ?? null)]);
  }

  /**
   * Implements contract views.snapshots, operation write.
   *
   * Writes the files static copies read again. A source calls it when its records changed without a page being saved.
   *
   * @param object $ctx
   * @return array  { written }
   */
  public function viewsSnapshotsWrite($ctx) { return ['written' => $this->writeFiles($ctx)]; }

  /**
   * Implements hook entity.before.create.
   *
   * Holds every new view to the same rules, whoever writes it: a title, a source, whole filters, a known display.
   *
   * @param object $ctx
   * @return array  the view, cleaned
   */
  public function entityBeforeCreate($ctx) { return $this->guard($ctx); }
  /**
   * Implements hook entity.before.update.
   *
   * Holds a changed view to the same rules as a new one.
   *
   * @param object $ctx
   * @return array  the view, cleaned
   */
  public function entityBeforeUpdate($ctx) { return $this->guard($ctx); }
  /**
   * Implements hook entity.after.create.
   *
   * Notes that a record views can use was added, so the files static copies read are written again.
   *
   * @param object $ctx
   * @return void
   */
  public function entityAfterCreate($ctx) { $this->follow($ctx); }
  /**
   * Implements hook entity.after.update.
   *
   * Writes the files static copies read, so they show the view, or the records it lists, as they are now.
   *
   * @param object $ctx
   * @return void
   */
  public function entityAfterUpdate($ctx) { $this->follow($ctx); }
  /**
   * Implements hook entity.after.delete.
   *
   * Empties a deleted view's file, so a static copy shows nothing in its place, and takes a deleted record out of the others.
   *
   * @param object $ctx
   * @return void
   */
  public function entityAfterDelete($ctx) { $this->follow($ctx); }
  /**
   * Implements hook transaction.before.end.
   *
   * Writes the files static copies read once, however many records views can use were saved together.
   *
   * @param object $ctx  subject: the transaction
   * @return void
   */
  public function transactionBeforeEnd($ctx) { if (!empty($ctx->subject['marks']['viewsFiles'])) { $this->writeFiles($ctx); } }
  /**
   * Implements hook rebuild.after.
   *
   * Writes the results of every view a page or region shows, for copies of the site with no server.
   *
   * @param object $ctx
   * @return void
   */
  public function rebuildAfter($ctx) { $this->writeFiles($ctx); }
  /**
   * Implements hook plugin.after.enable.
   *
   * A plugin that ships views or offers a source is on: the files are written again with what it brought.
   *
   * @param object $ctx
   * @return void
   */
  public function pluginAfterEnable($ctx) { $this->writeFiles($ctx); }
  /**
   * Implements hook plugin.after.disable.
   *
   * A plugin's views and sources are gone: the files of views that needed them are emptied.
   *
   * @param object $ctx
   * @return void
   */
  public function pluginAfterDisable($ctx) { if (($ctx->subject['id'] ?? '') !== 'views') { $this->writeFiles($ctx, $ctx->subject['id']); } }
  /**
   * Implements hook plugin.after.upgrade.
   *
   * A new version may ship its views changed: the files are written again.
   *
   * @param object $ctx
   * @return void
   */
  public function pluginAfterUpgrade($ctx) { $this->writeFiles($ctx); }
}

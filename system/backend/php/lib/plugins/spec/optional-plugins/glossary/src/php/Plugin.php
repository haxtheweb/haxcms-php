<?php
// Glossary (PHP). Mirrors src/nodejs/index.js. Terms render as core's vocab-term element, so the plugin ships no element.
class GlossaryPlugin {
  private static function esc($s) { return strtr((string) $s, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;']); }
  private static function norm($t) { return mb_strtolower(trim((string) $t), 'UTF-8'); }
  private static function text($v) { return is_string($v) ? trim($v) : ''; }
  private const PAGE_SIZE = 25;
  // the most a term, its other names and its definition hold, in characters
  private const MAX = ['term' => 200, 'aliases' => 1000, 'definition' => 2000];

  /**
   * An id no term has yet, so adding never replaces one: a name in use is then refused as a duplicate, and names that
   * read the same in an id (C++ and C#) each get a record. Letters outside a-z are written as their code points.
   */
  private static function newId($ctx, $term) {
    $s = preg_replace_callback('/[^\x00-\x7F]/u', function ($m) { return 'u' . dechex(mb_ord($m[0], 'UTF-8')); }, self::norm($term));
    $base = 'term-' . preg_replace('/[^a-z0-9]+/', '-', (string) $s);
    $taken = array_column($ctx->entities->list('glossaryTerm'), 'uuid');
    $id = $base;
    for ($n = 2; in_array($id, $taken, true); $n++) { $id = "$base-$n"; }
    return $id;
  }

  /** the names of a term: itself, then its aliases */
  private static function namesOf($t) { return array_merge([$t['term'] ?? ''], $t['aliases'] ?? []); }

  /** the first name of $t that another term already has, or "" */
  private static function takenName($t, $all) {
    $names = [];
    foreach ($all as $x) {
      if (($x['uuid'] ?? null) === ($t['uuid'] ?? null)) { continue; }
      foreach (self::namesOf($x) as $n) { $names[self::norm($n)] = true; }
    }
    foreach (self::namesOf($t) as $n) { if (isset($names[self::norm($n)])) { return self::norm($n); } }
    return '';
  }

  private static function sorted($all) {
    usort($all, function ($a, $b) { return strcmp(self::norm($a['term'] ?? ''), self::norm($b['term'] ?? '')); });
    return $all;
  }

  /**
   * Implements operation glossaryList.
   *
   * Lists the glossary terms in alphabetical order.
   *
   * @param object $ctx
   * @return array  glossaryTerm records.
   */
  public function glossaryList($ctx) {
    return self::sorted($ctx->entities->list('glossaryTerm'));
  }

  /**
   * Implements operation glossaryCreate.
   *
   * Adds a term with its definition and aliases; the entity hooks refuse duplicates and terms without a definition.
   *
   * @param object $ctx
   * @param array $req  body: term, definition, aliases.
   * @return array  the stored term, or a 409/422 response.
   */
  public function glossaryCreate($ctx, $req) {
    $b = $req['body'] ?? [];
    $term = trim((string) ($b['term'] ?? ''));
    $r = $ctx->entities->save('glossaryTerm', [
      'uuid' => self::newId($ctx, $b['term'] ?? ''),
      'term' => $term,
      'definition' => trim((string) ($b['definition'] ?? '')),
      'aliases' => array_map('strval', $b['aliases'] ?? []),
    ]);
    if (!empty($r['veto'])) { return ['status' => $r['veto']['status'] ?? 409, 'body' => ['error' => $r['veto']['message']]]; }
    return $r['record'];
  }

  /**
   * Implements operation glossaryScreen.
   *
   * The plugin's screen in Site Settings: a form that adds a term, or changes the one whose Edit was pressed, and
   * every term in alphabetical order with its definition.
   *
   * @param object $ctx
   * @param array $req  query: page, edit (a term's uuid).
   * @return array  the screen document (spec/07 7.1a).
   */
  public function glossaryScreen($ctx, $req) {
    $q = $req['query'] ?? [];
    $all = self::sorted($ctx->entities->list('glossaryTerm'));
    $editing = null;
    foreach ($all as $t) { if ($t['uuid'] === (is_scalar($q['edit'] ?? null) ? (string) $q['edit'] : '')) { $editing = $t; } }
    $asked = is_numeric($q['page'] ?? null) ? (int) $q['page'] : 1;
    $page = min(max(1, $asked), max(1, (int) ceil(count($all) / self::PAGE_SIZE)));
    $names = function ($t) { return implode(', ', $t['aliases'] ?? []); };
    return [
      'title' => 'Glossary',
      'description' => 'Each term is explained where it first appears on a page.',
      'query' => ['page' => $page] + ($editing ? ['edit' => $editing['uuid']] : []),
      'blocks' => [
        [
          'type' => 'form',
          'id' => $editing ? 'edit' : 'add',
          'title' => $editing ? "Edit {$editing['term']}" : 'Add a term',
          'fields' => [
            ['property' => 'term', 'title' => 'Term', 'inputMethod' => 'textfield', 'required' => true],
            ['property' => 'definition', 'title' => 'Definition', 'inputMethod' => 'textarea', 'required' => true],
            ['property' => 'aliases', 'title' => 'Other names', 'description' => 'Separated by commas, such as APIs. Each one gets the same definition', 'inputMethod' => 'textfield'],
          ],
          'values' => $editing ? ['term' => $editing['term'], 'definition' => $editing['definition'], 'aliases' => $names($editing)] : ['term' => '', 'definition' => '', 'aliases' => ''],
          'body' => $editing ? ['uuid' => $editing['uuid']] : (object) [],
          'operation' => 'glossarySave',
          'label' => $editing ? 'Save term' : 'Add term',
          'icon' => $editing ? 'icons:check' : 'icons:add',
        ] + ($editing ? ['param' => 'edit'] : []),
        [
          'type' => 'table',
          'caption' => 'Terms',
          'columns' => [['key' => 'term', 'label' => 'Term'], ['key' => 'definition', 'label' => 'Definition'], ['key' => 'aliases', 'label' => 'Other names']],
          'rows' => array_map(function ($t) use ($names) { return ['uuid' => $t['uuid'], 'term' => $t['term'], 'definition' => $t['definition'], 'aliases' => $names($t)]; }, array_slice($all, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE)),
          'rowKey' => 'uuid',
          'select' => true,
          'rowAction' => ['label' => 'Edit', 'icon' => 'icons:create', 'param' => 'edit'],
          'empty' => 'No terms yet. Add the first one above.',
          'paging' => ['page' => $page, 'pageSize' => self::PAGE_SIZE, 'total' => count($all)],
        ],
        ['type' => 'actions', 'items' => [['id' => 'delete', 'label' => 'Delete terms', 'icon' => 'icons:delete', 'variant' => 'danger', 'operation' => 'glossaryDelete', 'selection' => 'required', 'confirm' => 'Delete the checked terms? Pages stop explaining them.']]],
      ],
    ];
  }

  /**
   * Implements operation glossarySave.
   *
   * Adds a term from the screen's form, or changes the one whose uuid is given.
   *
   * @param object $ctx
   * @param array $req  body: term, definition, aliases (names separated by commas), uuid?.
   * @return array  term and message, or a 404/409/422 response.
   */
  public function glossarySave($ctx, $req) {
    $b = is_array($req['body'] ?? null) ? $req['body'] : [];
    $bad = function ($status, $error) { return ['status' => $status, 'body' => ['error' => $error]]; };
    $uuid = self::text($b['uuid'] ?? null);
    $saved = $uuid !== '' ? $ctx->entities->get('glossaryTerm', $uuid) : null;
    if ($uuid !== '' && !$saved) { return $bad(404, 'That term is not in the glossary any more'); }
    foreach (self::MAX as $key => $max) {
      if (mb_strlen(self::text($b[$key] ?? null), 'UTF-8') > $max) { return $bad(422, 'The ' . ($key === 'aliases' ? 'other names are' : "$key is") . " longer than $max characters"); }
    }
    $aliases = array_values(array_unique(array_filter(array_map('trim', explode(',', self::text($b['aliases'] ?? null))), function ($a) { return $a !== ''; })));
    $r = $ctx->entities->save('glossaryTerm', ['uuid' => $uuid !== '' ? $uuid : self::newId($ctx, self::text($b['term'] ?? null)), 'term' => self::text($b['term'] ?? null), 'definition' => self::text($b['definition'] ?? null), 'aliases' => $aliases] + ($saved ?: []));
    if (!empty($r['veto'])) { return $bad($r['veto']['status'] ?? 409, $r['veto']['message']); }
    return ['term' => $r['record'], 'message' => $uuid !== '' ? 'Term saved' : 'Term added'];
  }

  /**
   * Implements operation glossaryDelete.
   *
   * Deletes the terms checked on the screen.
   *
   * @param object $ctx
   * @param array $req  body.ids: the uuids of the terms.
   * @return array  deleted and message.
   */
  public function glossaryDelete($ctx, $req) {
    $ids = is_array($req['body']['ids'] ?? null) ? array_map('strval', array_filter($req['body']['ids'], 'is_scalar')) : [];
    $deleted = 0;
    foreach ($ctx->entities->list('glossaryTerm') as $t) {
      if (!in_array($t['uuid'], $ids, true)) { continue; }
      $r = $ctx->entities->delete('glossaryTerm', $t['uuid']);
      if (empty($r['veto'])) { $deleted++; }
    }
    return ['deleted' => $deleted, 'message' => "Deleted $deleted " . ($deleted === 1 ? 'term' : 'terms')];
  }

  /**
   * Implements hook entity.before.create.
   *
   * Refuses a new glossary term without a definition, or whose name or aliases are already in the glossary. The
   * entity hooks guard the glossary for every writer (this plugin's route, an import, another plugin).
   *
   * @param object $ctx  subject: the glossaryTerm record being created.
   * @return array  the term, or a veto.
   */
  public function entityBeforeCreate($ctx) {
    $t = $ctx->subject;
    if (empty($t['term']) || empty($t['definition'])) { return $ctx->veto('a term needs a definition', 422); }
    $taken = self::takenName($t, $ctx->entities->list('glossaryTerm'));
    return $taken !== '' ? $ctx->veto("\"$taken\" is already in the glossary", 409) : $t;
  }

  /**
   * Implements hook entity.before.update.
   *
   * Refuses a glossary term update that leaves out the term or its definition, or that takes a name another term has, for every writer.
   *
   * @param object $ctx  subject: the glossaryTerm record as updated; previous: the stored record.
   * @return array  the term, or a veto.
   */
  public function entityBeforeUpdate($ctx) {
    $t = $ctx->subject;
    if (empty($t['term']) || empty($t['definition'])) { return $ctx->veto('a term needs a definition', 422); }
    $taken = self::takenName($t, $ctx->entities->list('glossaryTerm'));
    return $taken !== '' ? $ctx->veto("\"$taken\" is already in the glossary", 409) : $t;
  }

  /**
   * Implements hook render.after.body.
   *
   * Places glossary-mount, which explains the terms on each page as the site's front end draws it: what the server
   * put in the content is replaced by then. Nothing is placed while the glossary is empty.
   *
   * @param object $ctx  subject: the render context (body).
   * @return array|null  the context with the mount added.
   */
  public function renderAfterBody($ctx) {
    $terms = array_map(function ($t) { return ['names' => self::namesOf($t), 'definition' => (string) ($t['definition'] ?? '')]; }, self::sorted($ctx->entities->list('glossaryTerm')));
    if (!$terms) { return null; }
    $out = $ctx->subject;
    $out['body']['end'][] = '<glossary-mount hidden data-terms="' . self::esc(json_encode($terms, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '"></glossary-mount>';
    return $out;
  }

  /**
   * Implements hook render.after.content.
   *
   * Wraps the first appearance of each term in the page text in core's <vocab-term> with its definition, never
   * inside tags, links, headings or code.
   *
   * @param object $ctx  subject: the render state (page, content).
   * @return array|null  the render state with terms marked, or null when the glossary is empty.
   */
  public function renderAfterContent($ctx) {
    $terms = [];
    foreach ($ctx->entities->list('glossaryTerm') as $t) {
      foreach (array_merge([$t['term'] ?? ''], $t['aliases'] ?? []) as $name) { $terms[] = ['name' => (string) $name, 'def' => (string) ($t['definition'] ?? '')]; }
    }
    if (!$terms) { return null; }
    usort($terms, function ($a, $b) { return mb_strlen($b['name'], 'UTF-8') - mb_strlen($a['name'], 'UTF-8'); });
    $seen = [];
    // A tag's attributes may hold < and > inside quotes (HTML serializers, haxcms-php's storage among them, only escape & and
    // " in attribute values), so a tag is matched by skipping quoted strings, not by stopping at the first >.
    $parts = preg_split('/(<(?:[^>"\']|"[^"]*"|\'[^\']*\')+>)/', (string) $ctx->subject['content'], -1, PREG_SPLIT_DELIM_CAPTURE);
    $skip = 0;
    foreach ($parts as $i => $p) {
      if (strncmp($p, '<', 1) === 0) {
        if (preg_match('/^<(a|h[1-6]|code|pre|vocab-term)\b/i', $p)) { $skip++; }
        elseif (preg_match('/^<\/(a|h[1-6]|code|pre|vocab-term)>/i', $p)) { $skip = max(0, $skip - 1); }
        continue;
      }
      if ($skip) { continue; }
      // pieces of this text node; a matched term becomes an array, so a later term never matches inside one
      $pieces = [$p];
      foreach ($terms as $t) {
        if (isset($seen[self::norm($t['def'])])) { continue; }
        $re = '/\b' . preg_quote($t['name'], '/') . '\b/iu';
        foreach ($pieces as $j => $piece) {
          if (!is_string($piece)) { continue; }
          if (!preg_match($re, $piece, $m, PREG_OFFSET_CAPTURE)) { continue; }
          $seen[self::norm($t['def'])] = true;
          $at = $m[0][1];
          array_splice($pieces, $j, 1, [substr($piece, 0, $at), ['word' => $m[0][0], 'def' => $t['def']], substr($piece, $at + strlen($m[0][0]))]);
          break;
        }
      }
      // the matched words are page text (already HTML), so only a quote needs escaping to sit in the term attribute
      $parts[$i] = implode('', array_map(function ($x) {
        return is_string($x) ? $x : '<vocab-term term="' . str_replace('"', '&quot;', $x['word']) . '" information="' . self::esc($x['def']) . '" popover-mode>' . $x['word'] . '</vocab-term>';
      }, $pieces));
    }
    $out = $ctx->subject;
    $out['content'] = implode('', $parts);
    return $out;
  }
}

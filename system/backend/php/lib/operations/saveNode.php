<?php
include_once dirname(__FILE__) . '/../FileContentScanner.php';
include_once dirname(__FILE__) . '/../PageImageInfo.php';
include_once dirname(__FILE__) . '/../OutlineUpkeep.php';
include_once dirname(__FILE__) . '/../PageImageCuts.php';
include_once dirname(__FILE__) . '/../PageSaveSummary.php';
trait OperationsRouteSaveNode {
  public function saveNode() {
    if (isset($this->params['site_token']) && $GLOBALS['HAXCMS']->validateRequestToken($this->params['site_token'], $this->getSiteTokenUserName() . ':' . $this->params['site']['name'])) {
      $site = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);
      
      $schema = array();
      if (isset($this->params['node']['body'])) {
        $body = $this->params['node']['body'];
        // we ship the schema with the body
        if (isset($this->params['node']['schema'])) {
          $schema = $this->params['node']['schema'];
        }
      }
      $details = array();
      // if we have details object then merge configure and advanced
      if (isset($this->params['node']['details'])) {
        foreach ($this->params['node']['details']['node']['configure'] as $key => $value) {
          $details[$key] = $value;
        }
        foreach ($this->params['node']['details']['node']['advanced'] as $key => $value) {
          $details[$key] = $value;
        }
      }
      // update the page's content, using manifest to find it
      // this ensures that writing is always to what the file system
      // determines to be the correct page
      // @todo review this step by step
      $page = $site->loadNode($this->params['node']['id']);
      // a locked page is changed by nothing but unlocking it (the setLocked
      // item operation); the lock a save carries applies to an unlocked page
      if (OutlineUpkeep::isLocked($page)) {
        return array(
          '__failed' => array(
            'status' => 423,
            'message' => 'Page is locked',
            'reason' => 'locked',
          )
        );
      }
      if ($page) {
        // convert web location for loading into file location for writing
        if (isset($body)) {
          $bytes = 0;
          // see if we have multiple pages / this page has been told to split into multiple
          $pageData = $GLOBALS['HAXCMS']->pageBreakParser($body);
          // only content after a <page-break> is written; without one nothing
          // would be saved, so say so instead of answering 200
          // (mirrors the NodeJS saveNode fix, haxcms-nodejs PR #45; an empty
          // string body is treated like a missing body there, so keep that)
          if ($body !== '' && count($pageData) === 0) {
            return array(
              '__failed' => array(
                'status' => 400,
                'message' => 'body must contain a <page-break> element; only content after it is saved',
              )
            );
          }
          // haxtheweb/issues#3542 A4: the POSTed page is written once, from
          // its own page-break: the one naming its id, else the first one
          // with no id. Any other page-break with no id is a new page after it
          // (when pages can be added), never another write over the POSTed
          // page, so a page-break appended to the content can't replace the
          // page's content, title or tags. Same rule in haxcms-nodejs.
          $postedId = (string) $page->id;
          $postedPage = $page;
          $postedClaimed = false;
          foreach ($pageData as $data) {
            if (isset($data["attributes"]["item-id"]) && $data["attributes"]["item-id"] !== '' && (string) $data["attributes"]["item-id"] === $postedId) {
              $postedClaimed = true;
            }
          }
          foreach ($pageData as $key => $data) {
            if (!isset($data["attributes"]["item-id"]) || $data["attributes"]["item-id"] === '') {
              if (!$postedClaimed) {
                $pageData[$key]["attributes"]["item-id"] = $postedId;
                $postedClaimed = true;
              }
              else {
                unset($pageData[$key]["attributes"]["item-id"]);
              }
            }
          }
          // refused before anything is written: a page-break naming another
          // page that is locked, or a new page when pages can't be added
          foreach ($pageData as $data) {
            $target = isset($data["attributes"]["item-id"]) ? $site->loadNode($data["attributes"]["item-id"]) : null;
            if ($target && OutlineUpkeep::isLocked($target)) {
              return array(
                '__failed' => array(
                  'status' => 423,
                  'message' => 'Page is locked',
                  'reason' => 'locked',
                )
              );
            }
            if (!$target && !$this->platformAllows($site, 'addPage')) {
              return array(
                '__failed' => array(
                  'status' => 403,
                  'message' => 'Adding pages is disabled for this site',
                )
              );
            }
          }
          // new pages go right after the POSTed page, under the same parent
          $addedAfter = 0;
          // whether this save wrote the POSTed page (a body can name only others)
          $postedWritten = false;
          foreach ($pageData as $data) {
            if (isset($data["attributes"]["item-id"]) && (string) $data["attributes"]["item-id"] === $postedId) {
              $postedWritten = true;
            }
          }
          foreach($pageData as $data) {
            // a page-break with no title attribute at all says nothing about
            // the title: an existing page keeps its own (agents, imports and
            // the API can send one). A blank title, or the text "null", is a
            // title that was cleared and saves the default, as does a new page
            // with none. Same rule in haxcms-nodejs.
            if (!array_key_exists("title", $data["attributes"])) {
              $existing = isset($data["attributes"]["item-id"]) ? $site->loadNode($data["attributes"]["item-id"]) : null;
              if ($existing && !SanitizeContent::isBlankPageTitle($existing->title)) {
                $data["attributes"]["title"] = $existing->title;
              }
            }
            if (!isset($data["attributes"]["title"]) || SanitizeContent::isBlankPageTitle(SanitizeContent::plainText($data["attributes"]["title"]))) {
              $data["attributes"]["title"] = SanitizeContent::DEFAULT_PAGE_TITLE;
            }
            if (!isset($data["attributes"]["path"]) || $data["attributes"]["path"] == '#') {
              $data["attributes"]["path"] = $data["attributes"]["title"];
            }
            // verify this pages does not exist; this is only possible if we parse multiple page-break
            // a capability that is not supported currently beyond experiments
            $page = isset($data["attributes"]["item-id"]) ? $site->loadNode($data["attributes"]["item-id"]) : null;
            if (!$page) {
              if (!$this->platformAllows($site, 'addPage')) {
                return array(
                  '__failed' => array(
                    'status' => 403,
                    'message' => 'Adding pages is disabled for this site',
                  )
                );
              }
              // generate a new item based on the site
              $nodeParams = array(
                "node" => array(
                  "title" => $data["attributes"]["title"],
                  "id" => isset($data["attributes"]["item-id"]) ? $data["attributes"]["item-id"] : null,
                  "location" => $data["attributes"]["path"],
                )
              );
              if (!isset($data["attributes"]["item-id"])) {
                // split from the POSTed page: placed right after it
                $addedAfter++;
                if (isset($postedPage->parent) && is_string($postedPage->parent) && $postedPage->parent !== '') {
                  $nodeParams['parent'] = $postedPage->parent;
                  $nodeParams['indent'] = isset($postedPage->indent) ? $postedPage->indent : null;
                }
                $nodeParams['order'] = intval(isset($postedPage->order) ? $postedPage->order : 0) + $addedAfter;
              }
              $item = $site->itemFromParams($nodeParams);
              // generate the boilerplate to fill this page
              $site->recurseCopy(
                  HAXCMS_ROOT . '/system/boilerplate/page/default',
                  $site->directory .
                      '/' .
                      $site->manifest->metadata->site->name .
                      '/' .
                      str_replace('/index.html', '', $item->location)
              );
              // add the item back into the outline schema; pages after a split
              // move down one place for it
              if (!isset($data["attributes"]["item-id"])) {
                OutlineUpkeep::compactSiblingOrders($site->manifest->items);
                $item->order = OutlineUpkeep::orderOf($postedPage) + $addedAfter;
              }
              $site->manifest->addItem($item);
              $placed = $site->loadNode($item->id);
              if (!isset($data["attributes"]["item-id"]) && $placed) {
                OutlineUpkeep::makeRoomFor($site->manifest->items, $placed);
                OutlineUpkeep::compactSiblingOrders($site->manifest->items);
              }
              $site->manifest->save();
              $site->gitCommit('Page added: ' . $item->title . ' (' . $item->id . ')');
              // possible the item-id had to be made by back end
              $data["attributes"]["item-id"] = $item->id;
            }
            // now this should exist if it didn't a minute ago
            $page = $site->loadNode($data["attributes"]["item-id"]);
            $sanitizedContent = SanitizeContent::sanitizeHTMLForStorage($data['content']);
            // what the page was before this save, for the commit summary
            $sendsDescription = isset($data["attributes"]["description"]) && $data["attributes"]["description"] != '';
            $detailsBeforeSave = PageSaveSummary::detailsSnapshot($page, $sendsDescription);
            $contentBeforeSave = (string) $site->getPageContent($page);
            // DRAFT plugin platform (haxtheweb/issues#3356, mirrors haxcms-nodejs#138): page.before.save
            // (entity.before.update on page) may change the content or the plugin's own metadata.plugins.<id>
            // fields, or veto the save before anything is written
            $pluginPrevious = null;
            $pluginRecord = null;
            if (getenv('HAXCMS_PLUGINS') !== 'off') {
              include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
              $pageRecord = json_decode(json_encode($page), true);
              $pluginPrevious = $pageRecord;
              $pluginPrevious['content'] = (string) $site->getPageContent($page);
              $proposed = $pageRecord;
              $proposed['title'] = isset($data["attributes"]["title"]) && $data["attributes"]["title"] ? SanitizeContent::plainText($data["attributes"]["title"]) : $page->title;
              $proposed['content'] = $sanitizedContent;
              $pre = HAXCMSPluginSystem::before($site, 'page', $proposed, $pluginPrevious, array('user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName())));
              if (!empty($pre['veto'])) {
                return HAXCMSPluginSystem::vetoFailure($pre['veto']);
              }
              $pluginRecord = $pre['record'];
              // core sanitizes whatever plugins hand back, as it does for authors
              $sanitizedContent = SanitizeContent::sanitizeHTMLForStorage((string) ($pluginRecord['content'] ?? $sanitizedContent));
            }
            // @todo make sure that we stripped off page-break
            // and now save WITHOUT the top level page-break
            // to avoid duplication issues
            $bytes = $page->writeLocation(
              $sanitizedContent,
              HAXCMS_ROOT .
              '/' .
              $GLOBALS['HAXCMS']->sitesDirectory .
              '/' .
              $site->manifest->metadata->site->name .
              '/'
            );
            if ($bytes === false) {
              return array(
                '__failed' => array(
                  'status' => 500,
                  'message' => 'failed to write',
                )
              );
            } else {
                // framed photos (ddd-hero) and simple-img variants are served
                // from files made at save time; a photo that can't be cut
                // shows as the original (best effort, never fails the save)
                PageImageCuts::cut($site->pageImageCutsDirectory(), $sanitizedContent);
                // sanity check
                if (!isset($page->metadata)) {
                  $page->metadata = new stdClass();
                }
                // the title as stored before this save: pathauto below only
                // regenerates the slug when this save renames the page
                $titleBeforeSave = isset($page->title) ? (string)$page->title : '';
                // update attributes in the page
                if (isset($data["attributes"]["title"])) {
                  // decode entities and strip tags so manifest stores clean text
                  // Security (SEC-SANITIZE): decode BEFORE stripping so encoded tags can't survive
                  // stored without leading or trailing white space
                  $page->title = SanitizeContent::trimTitle(SanitizeContent::plainText($data["attributes"]["title"]));
                }
                // support for defining and updating overridePathauto (manual slug lock).
                // Mirrors NodeJS saveNode.js. The override-pathauto attribute is a
                // Boolean reflected attribute, so it is present when the user has
                // the override checked and ABSENT when they uncheck it (Lit removes
                // the attribute when the Boolean is false). Use array_key_exists to
                // detect presence (boolean attrs parse to null). The else branch
                // clears the override so the page returns to automatic slug
                // behavior. This must run BEFORE the pathauto regen block below.
                if (array_key_exists("override-pathauto", $data["attributes"])) {
                  $val = $data["attributes"]["override-pathauto"];
                  $page->metadata->overridePathauto = ($val !== false && $val !== 'false');
                }
                else {
                  // attribute absent means the user unchecked the override toggle.
                  // Clear it so the page returns to automatic slug behavior.
                  $page->metadata->overridePathauto = false;
                }
                // an empty slug attribute says nothing about the slug (the page
                // keeps its own), as in haxcms-nodejs; it used to become
                // "blank" (haxtheweb/issues#3520)
                if (
                  isset($data["attributes"]["slug"]) &&
                  is_string($data["attributes"]["slug"]) &&
                  trim($data["attributes"]["slug"]) !== ''
                ) {
                  // machine name should more aggressively scrub the slug than
                  // clean title; no segment may be the reserved "x" route
                  // @todo need to verify this doesn't already exist
                  $page->slug = HAXCMSSite::reserveSlugRoutes(
                    $GLOBALS['HAXCMS']->generateSlugName($data["attributes"]["slug"])
                  );
                }
                // a content save never moves the page: the page-break's parent,
                // order and depth are ignored. The client renumbers sibling
                // orders when it loads the outline, so those values need not
                // match the outline; pages move through the item operations.
                // allow setting theme via page break
                if (isset($data["attributes"]["developer-theme"]) && $data["attributes"]["developer-theme"] != '') {
                  $themes = $GLOBALS['HAXCMS']->getThemes();
                  $value = SanitizeContent::sanitizeSettingText($data["attributes"]["developer-theme"]);
                  // support for removing the custom theme or applying none
                  if ($value == '_none_' || $value == '' || !$value || !isset($themes->{$value})) {
                    unset($page->metadata->theme);
                  }
                  // ensure it exists
                  else if (isset($themes->{$value})) {
                    $page->metadata->theme = $themes->{$value};
                    $page->metadata->theme->key = $value;
                  }
                }
                else if (isset($page->metadata->theme)) {
                  unset($page->metadata->theme);
                }
                // boolean so these are either there or not
                // historically we are published if this value is not set
                // and that will remain true however as we save / update pages
                // this will ensure that we set things to published
                if (isset($data["attributes"]["published"])) {
                  $page->metadata->published = true;
                }
                else {
                  $page->metadata->published = false;
                }
                // support for defining and updating page type
                if (isset($data["attributes"]["page-type"]) && $data["attributes"]["page-type"] != '') {
                  $page->metadata->pageType = $data["attributes"]["page-type"];
                }
                // they sent across nothing but we had something previously
                else if (isset($page->metadata->pageType)) {
                  unset($page->metadata->pageType);
                }
                // support for defining and updating hideInMenu. The hide-in-menu
                // attribute is a Boolean reflected attribute, so it is present as a
                // bare word when the user checks the toggle and ABSENT when they
                // uncheck it (Lit removes the attribute when the Boolean is false).
                // parse_attributes stores bare attrs as null, so isset() returns
                // false even when the attribute is present; use array_key_exists
                // to detect presence, mirroring override-pathauto above and the
                // NodeJS saveNode.js typeof !== 'undefined' check.
                if (array_key_exists("hide-in-menu", $data["attributes"])) {
                  $page->metadata->hideInMenu = true;
                }
                else {
                  $page->metadata->hideInMenu = false;
                }
                // "Hide page title" (page-break hide-title): the title shows unless
                // the page hides it, so it is only stored while it is on. Bare
                // attribute, so array_key_exists as with hide-in-menu.
                if (array_key_exists("hide-title", $data["attributes"])) {
                  $page->metadata->hideTitle = true;
                }
                else if (property_exists($page->metadata, 'hideTitle')) {
                  unset($page->metadata->hideTitle);
                }
                // support for defining and updating related-items
                if (isset($data["attributes"]["related-items"]) && $data["attributes"]["related-items"] != '') {
                  $page->metadata->relatedItems = SanitizeContent::sanitizeMetadataValue(
                    $data["attributes"]["related-items"]
                  );
                }
                // they sent across nothing but we had something previously
                else if (isset($page->metadata->relatedItems)) {
                  unset($page->metadata->relatedItems);
                }
                // support for defining and updating image
                if (isset($data["attributes"]["image"]) && $data["attributes"]["image"] != '') {
                  $page->metadata->image = SanitizeContent::sanitizeURLValue(
                    $data["attributes"]["image"],
                    ''
                  );
                }
                // they sent across nothing but we had something previously
                else if (isset($page->metadata->image)) {
                  unset($page->metadata->image);
                }
                // support for defining and updating page type
                if (isset($data["attributes"]["tags"]) && $data["attributes"]["tags"] != '') {
                  $page->metadata->tags = SanitizeContent::plainText(
                    $data["attributes"]["tags"]
                  );
                }
                // they sent across nothing but we had something previously
                else if (isset($page->metadata->tags)) {
                  unset($page->metadata->tags);
                }
                // support for defining and updating page accentColor
                if (isset($data["attributes"]["accent-color"]) && $data["attributes"]["accent-color"] != '') {
                  $page->metadata->accentColor = SanitizeContent::sanitizeMetadataValue(
                    $data["attributes"]["accent-color"]
                  );
                }
                // they sent across nothing but we had something previously
                else if (isset($page->metadata->accentColor)) {
                  unset($page->metadata->accentColor);
                }
                // support for defining and updating page type
                if (isset($data["attributes"]["icon"]) && $data["attributes"]["icon"] != '') {
                  $page->metadata->icon = SanitizeContent::sanitizeMetadataValue(
                    $data["attributes"]["icon"],
                    false
                  );
                }
                // they sent across nothing but we had something previously
                else if (isset($page->metadata->icon)) {
                  unset($page->metadata->icon);
                }
                // support for defining an image to represent the page
                if (isset($data["attributes"]["image"]) && $data["attributes"]["image"] != '') {
                  $page->metadata->image = SanitizeContent::sanitizeURLValue(
                    $data["attributes"]["image"],
                    ''
                  );
                }
                // they sent across nothing but we had something previously
                else if (isset($page->metadata->image)) {
                  unset($page->metadata->image);
                }
                // how the page image is framed at each screen size, for themes
                // that show it as a banner (page-break image-framing;
                // haxtheweb/issues#2976): only well-formed rects are kept, and
                // only while the page has an image. Attribute values arrive
                // entity-encoded: decode before parsing. Mirrors
                // haxcms-nodejs saveNode.
                $imageFraming = (isset($page->metadata->image) && $page->metadata->image &&
                  isset($data["attributes"]["image-framing"]) && is_string($data["attributes"]["image-framing"]))
                  ? ImageFraming::serializeFraming(SanitizeContent::plainText($data["attributes"]["image-framing"]))
                  : '';
                if ($imageFraming !== '') {
                  $page->metadata->imageFraming = $imageFraming;
                }
                else if (property_exists($page->metadata, 'imageFraming')) {
                  unset($page->metadata->imageFraming);
                }
                // support for defining and updating author
                if (isset($data["attributes"]["author"]) && $data["attributes"]["author"] != '') {
                  $page->metadata->author = SanitizeContent::sanitizeMetadataValue(
                    $data["attributes"]["author"]
                  );
                }
                // they sent across nothing but we had something previously
                else if (isset($page->metadata->author)) {
                  unset($page->metadata->author);
                }
                // support for defining and updating linkUrl (page redirect)
                if (isset($data["attributes"]["link-url"]) && $data["attributes"]["link-url"] != '') {
                  $page->metadata->linkUrl = SanitizeContent::sanitizeURLValue(
                    $data["attributes"]["link-url"],
                    ''
                  );
                }
                // they sent across nothing but we had something previously
                else if (isset($page->metadata->linkUrl)) {
                  unset($page->metadata->linkUrl);
                }
                // support for defining and updating linkTarget (redirect window target)
                if (isset($data["attributes"]["link-target"]) && $data["attributes"]["link-target"] != '') {
                  $page->metadata->linkTarget = SanitizeContent::sanitizeMetadataValue(
                    $data["attributes"]["link-target"]
                  );
                }
                // they sent across nothing but we had something previously
                else if (isset($page->metadata->linkTarget)) {
                  unset($page->metadata->linkTarget);
                }
                if (!isset($data["attributes"]["locked"])) {
                  $page->metadata->locked = false;
                }
                else {
                  $page->metadata->locked = true;
                }
                // update the updated timestamp
                $page->metadata->updated = time();
                $clean = strip_tags($body);
                // auto generate a text only description from first 200 chars
                // unless we were sent one to use
                if (isset($data["attributes"]["description"]) && $data["attributes"]["description"] != '') {
                  // Security (SEC-SANITIZE): decode BEFORE stripping
                  $page->description = SanitizeContent::plainText($data["attributes"]["description"]);
                }
                else {
                  // Security (SEC-SANITIZE): description is plain text derived
                  // from this page's body as saved (sanitized content, never
                  // the <page-break> element or its attributes)
                  $page->description = SanitizeContent::pageDescription($sanitizedContent);
                }
                $readtime = round(str_word_count($clean) / 200);
                // account for uber small body
                if ($readtime == 0) {
                  $readtime = 1;
                }
                $page->metadata->readtime = $readtime;
                // reset bc we rebuild this each page save
                $page->metadata->videos = array();
                $page->metadata->images = array();
                // pull schema apart and seee if we have any images
                // that other things could use for metadata / theming purposes
                foreach ($schema as $element) {
                  switch($element['tag']) {
                    case 'img':
                      if (isset($element['properties']['src'])) {
                        array_push($page->metadata->images, $element['properties']['src']);
                      }
                    break;
                    case 'a11y-gif-player':
                      if (isset($element['properties']['src'])) {
                        array_push($page->metadata->images, $element['properties']['src']);
                      }
                    break;
                    case 'media-image':
                      if (isset($element['properties']['source'])) {
                        array_push($page->metadata->images, $element['properties']['source']);
                      }
                    break;
                    case 'video-player':
                      if (isset($element['properties']['source'])) {
                        array_push($page->metadata->videos, $element['properties']['source']);
                      }
                    break;
                  }
                }
                $pathautoEnabled = $site->isPathautoEnabled();
                $overridePathauto = isset($page->metadata->overridePathauto) && $page->metadata->overridePathauto === true;
                // Canonical slug rule (praw KNOWLEDGE.md, haxtheweb/issues#3292):
                // a slug is regenerated only when the page's title or parent
                // changes, so shared URLs never move on a plain content save.
                // A content save never changes the parent, so only a rename
                // counts here (haxtheweb/issues#3520: a Kit page shipped as
                // "home" was renamed on its first body save).
                $renamedThisSave = ((string)$page->title !== $titleBeforeSave);
                if ($pathautoEnabled && !$overridePathauto && $renamedThisSave) {
                  $cleanTitle = $GLOBALS['HAXCMS']->cleanTitle($page->title);
                  $page->slug = $site->getUniqueSlugName($cleanTitle, $page, true);
                  $items = $site->manifest->items;
                  $site->manifest->items = $items;
                  $changedIds = array($page->id);
                  $keepGoing = true;
                  while ($keepGoing) {
                    $keepGoing = false;
                    foreach ($items as $item) {
                      if (in_array($item->parent, $changedIds) && !in_array($item->id, $changedIds)) {
                        $childOverride = isset($item->metadata->overridePathauto) && $item->metadata->overridePathauto === true;
                        if (!$childOverride) {
                          $childCleanTitle = $GLOBALS['HAXCMS']->cleanTitle($item->title);
                          $item->slug = $site->getUniqueSlugName($childCleanTitle, $item, true);
                          $changedIds[] = $item->id;
                          $keepGoing = true;
                        }
                      }
                    }
                  }
                }
                // #3043: rebuild page.metadata.files as a deduped uuid-string
                // array from a content path-scan. A file removed from the
                // content drops out of the set automatically.
                FileContentScanner::rebuildPageFilesUuids($site, $page, $sanitizedContent);
                // DRAFT plugin platform: keep the plugin-owned fields the before hooks set (core drops undeclared ones)
                if ($pluginRecord && isset($pluginRecord['metadata']['plugins'])) {
                  $page->metadata->plugins = json_decode(json_encode($pluginRecord['metadata']['plugins'] ?: new stdClass()));
                }
                // haxtheweb/issues#3293: site.json is written once, then the
                // generated files are rebuilt from it (it was written,
                // rebuilt from, then written again with the new timestamp).
                // The feeds' build date and the service worker's site.json
                // hash are now this save's; a failed site.json write leaves
                // site.json and the generated files as they were.
                // the page image's framing cuts, best effort like the content's
                PageImageCuts::cutPageImageFraming($site->pageImageCutsDirectory(), $page->metadata);
                // and its size and small copy, for themes that list pages
                PageImageInfo::describePage($site, $page);
                $site->updateNode($page, false);
                $site->writePageAlternateFormats($page, $sanitizedContent);
                // stamp the site as updated and save site.json in tree order
                // (orderTree), the same order every reordering save writes;
                // mirrors saveNode in haxcms-nodejs
                if (isset($site->manifest->metadata->site) && is_object($site->manifest->metadata->site)) {
                  $site->manifest->metadata->site->updated = time();
                }
                $site->manifest->save();
                $site->updateAlternateFormats();
                $site->gitCommit(
                  PageSaveSummary::summary(
                    $page,
                    $detailsBeforeSave,
                    PageSaveSummary::detailsSnapshot($page, $sendsDescription),
                    $contentBeforeSave !== $sanitizedContent
                  )
                );
                if (getenv('HAXCMS_PLUGINS') !== 'off') {
                  $afterRecord = json_decode(json_encode($page), true);
                  $afterRecord['content'] = $sanitizedContent;
                  HAXCMSPluginSystem::after($site, 'page', $afterRecord, $pluginPrevious);
                }
            }
          }
          // the answer is the POSTed page, never a page split from it; a body
          // that only names other pages answers the last one written, as before
          $answered = $postedWritten ? $site->loadNode($postedId) : $page;
          return array(
            'status' => 200,
            'data' => $answered ? $answered : $postedPage
          );
        }
      }
      else {
        return array(
          '__failed' => array(
            'status' => 500,
            'message' => 'failed to write',
          )
        );
      }
    }
    else {
      // Contract parity with saveManifest + the user_token routes: an
      // invalid/missing site_token is an auth rejection (403 'invalid site
      // token'), not a server write-fault. Previously this returned 500
      // 'failed to write', misreporting the auth failure as a write error.
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid site token',
        )
      );
    }
  }
}

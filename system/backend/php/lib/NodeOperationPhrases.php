<?php
/**
 * What a page detail operation did, in words a person reads ("Page
 * locked"). Page history's commit messages and the activity log both use
 * it, so they say the same thing (haxtheweb/issues#3546). haxcms-nodejs
 * nodeDetailOperations nodeOperationPhrase writes the same words.
 */
class NodeOperationPhrases {
  /**
   * @param string $operation the page detail operation (setLocked, ...)
   * @param object|array $page the page after the change
   * @return string|null null for an operation with no phrase of its own
   */
  public static function phrase($operation, $page) {
    if (is_array($page)) {
      $md = isset($page['metadata']) && is_array($page['metadata']) ? $page['metadata'] : array();
    }
    else {
      $md = (is_object($page) && isset($page->metadata) && is_object($page->metadata)) ? (array) $page->metadata : array();
    }
    $on = function ($flag) use ($md) {
      return isset($md[$flag]) && ($md[$flag] === true || $md[$flag] === 'true');
    };
    $unpublished = isset($md['published']) && ($md['published'] === false || $md['published'] === 'false');
    $phrases = array(
      'setTitle' => 'Page renamed',
      'setDescription' => 'Page description changed',
      'setTags' => 'Page tags changed',
      'setIcon' => 'Page icon changed',
      'setMedia' => 'Page image changed',
      'setImage' => 'Page image changed',
      'setRelatedItems' => 'Related pages changed',
      'setLocked' => $on('locked') ? 'Page locked' : 'Page unlocked',
      'setPublished' => $unpublished ? 'Page unpublished' : 'Page published',
      'setHideInMenu' => $on('hideInMenu') ? 'Page hidden from the menu' : 'Page shown in the menu',
      'setSlug' => 'Page address changed',
      'setOverridePathauto' => 'Page address setting changed',
      'moveUp' => 'Page moved up',
      'moveDown' => 'Page moved down',
      'indent' => 'Page moved in a level',
      'outdent' => 'Page moved out a level',
      'setParent' => 'Page moved',
    );
    return (is_string($operation) && isset($phrases[$operation])) ? $phrases[$operation] : null;
  }
}

<?php
class ImporterChooserPlugin
{
    public function importPlatformConvert($ctx, $input)
    {
        return ['title' => 'Chosen', 'items' => [['id' => 'item-1', 'title' => json_encode($input['include'] ?? null), 'parent' => null, 'content' => '<p>x</p>']]];
    }
    public function importPlatformInspect($ctx, $input)
    {
        // more than the backend may pass on: a duplicate, a kind it did not count, and something that is not a name
        return ['title' => 'Chosen', 'kinds' => ['page' => 3, 'quiz' => 2, 'files' => 1], 'selectable' => ['page', 'quiz', 'quiz', 'essay', 7]];
    }
}

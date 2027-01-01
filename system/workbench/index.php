<?php
// The workbench of a HAXcms that holds one site at the web root, where the
// root address is the site itself (SingleSite, haxtheweb/issues#2910).
define('HAXCMS_WORKBENCH', true);
chdir(dirname(__DIR__, 2));
require './index.php';

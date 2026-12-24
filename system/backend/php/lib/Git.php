<?php

/*
 * Git.php
 *
 * A PHP git library
 *
 * @package    Git.php
 * @version    0.1.4
 * @author     James Brumond
 * @copyright  Copyright 2013 James Brumond
 * @repo       http://github.com/kbjr/Git.php
 * @fork       ELMS:LN team
 * @license    MIT (elected from the upstream dual MIT / GPL-3.0 grant)
 *
 * Upstream license text: https://github.com/kbjr/Git.php/blob/master/license.txt
 * This distribution elects the MIT branch of the dual license. The MIT
 * copyright and permission notice below satisfy MIT's attribution
 * requirement in-file; the GPL-3.0 branch is not exercised here.
 *
 * MIT LICENSE
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE.
 */

if (__FILE__ == $_SERVER['SCRIPT_FILENAME']) {
    die('Bad load order');
}

// ------------------------------------------------------------------------

/**
 * Git Interface Class
 *
 * This class enables the creating, reading, and manipulation
 * of git repositories.
 *
 * @class  Git
 */
class Git
{
    /**
     * Git executable location
     *
     * @var string
     */
    protected static $bin = '/usr/bin/git';
    /**
     * Auto detect environment for mac
     */
    protected static function get_env_bin()
    {
        $uname = php_uname();
        // auto detect mac
        if (strpos($uname, 'Darwin') === 0) {
            return '/usr/local/bin/git';
        } else {
            return '/usr/bin/git';
        }
    }
    /**
     * Sets git executable path
     *
     * @param string $path executable location
     */
    public static function set_bin($path)
    {
        self::$bin = $path;
    }

    /**
     * Gets git executable path
     */
    public static function get_bin()
    {
        return self::$bin;
    }

    /**
     * Sets up library for use in a default Windows environment
     */
    public static function windows_mode()
    {
        self::set_bin('git');
    }

    /**
     * Create a new git repository
     *
     * Accepts a creation path, and, optionally, a source path
     *
     * @access  public
     * @param   string  repository path
     * @param   string  directory to source
     * @return  GitRepo
     */
    public static function &create($repo_path, $source = null, $remote = false, $reference = null)
    {
        return GitRepo::create_new($repo_path, $source, $remote, $reference);
    }

    /**
     * Open an existing git repository
     *
     * Accepts a repository path
     *
     * @access  public
     * @param   string  repository path
     * @return  GitRepo
     */
    public static function open($repo_path, $create_new = false)
    {
        return new GitRepo($repo_path, $create_new);
    }

    /**
     * Clones a remote repo into a directory and then returns a GitRepo object
     * for the newly created local repo
     *
     * Accepts a creation path and a remote to clone from
     *
     * @access  public
     * @param   string  repository path
     * @param   string  remote source
     * @param   string  reference path
     * @return  GitRepo
     **/
    public static function &clone_remote($repo_path, $remote, $reference = null)
    {
        return GitRepo::create_new($repo_path, $remote, true, $reference);
    }

    /**
     * Checks if a variable is an instance of GitRepo
     *
     * Accepts a variable
     *
     * @access  public
     * @param   mixed   variable
     * @return  bool
     */
    public static function is_repo($var)
    {
        if (!is_object($var)) {
            return false;
        }
        return get_class($var) == 'GitRepo';
    }
    /**
     * Constructor
     *
     * Accepts a repository path
     *
     * @access  public
     * @param   string  repository path
     * @param   bool    create if not exists?
     * @return  void
     */
    public function __construct(
        $repo_path = null,
        $create_new = false,
        $_init = true
    ) {
        $this->set_bin($this->get_env_bin());
    }
}

// ------------------------------------------------------------------------

/**
 * Git Repository Interface Class
 *
 * This class enables the creating, reading, and manipulation
 * of a git repository
 *
 * @class  GitRepo
 */
class GitRepo
{
    protected $repo_path = null;
    protected $bare = false;
    protected $envopts = array();

    /** @var string|null what git said when the last command failed, null when it worked */
    protected $last_failure = null;

    /** What git said when the last command failed, or null when it worked. */
    public function last_failure(): ?string
    {
        return $this->last_failure;
    }

    /**
     * Create a new git repository
     *
     * Accepts a creation path, and, optionally, a source path
     *
     * @access  public
     * @param   string  repository path
     * @param   string  directory to source
     * @param   string  reference path
     * @return  GitRepo
     */
    public static function &create_new(
        $repo_path,
        $source = null,
        $remote_source = false,
        $reference = null
    ) {
        if (
            is_dir($repo_path) &&
            file_exists($repo_path . "/.git") &&
            is_dir($repo_path . "/.git")
        ) {
            throw new Exception(
                '"' . $repo_path . '" is already a git repository'
            );
        } else {
            $repo = new self($repo_path, true, false);
            if (is_string($source)) {
                if ($remote_source) {
                    if (!is_dir($reference) || !is_dir($reference . '/.git')) {
                        throw new Exception(
                            '"' .
                                $reference .
                                '" is not a git repository. Cannot use as reference.'
                        );
                    } elseif (strlen($reference)) {
                        $reference = realpath($reference);
                    }
                    $repo->clone_remote($source, $reference);
                } else {
                    $repo->clone_from($source);
                }
            } else {
                $repo->run('init');
            }
            return $repo;
        }
    }

    /**
     * Constructor
     *
     * Accepts a repository path
     *
     * @access  public
     * @param   string  repository path
     * @param   bool    create if not exists?
     * @return  void
     */
    public function __construct(
        $repo_path = null,
        $create_new = false,
        $_init = true
    ) {
        if (is_string($repo_path)) {
            $this->set_repo_path($repo_path, $create_new, $_init);
        }
    }

    /**
     * Set the repository's path
     *
     * Accepts the repository path
     *
     * @access  public
     * @param   string  repository path
     * @param   bool    create if not exists?
     * @param   bool    initialize new Git repo if not exists?
     * @return  void
     */
    public function set_repo_path(
        $repo_path,
        $create_new = false,
        $_init = true
    ) {
        if (is_string($repo_path)) {
            if ($new_path = realpath($repo_path)) {
                $repo_path = $new_path;
                if (is_dir($repo_path)) {
                    // Is this a work tree?
                    if (
                        file_exists($repo_path . "/.git") &&
                        is_dir($repo_path . "/.git")
                    ) {
                        $this->repo_path = $repo_path;
                        $this->bare = false;
                        // Is this a bare repo?
                    } elseif (is_file($repo_path . "/config")) {
                        $parse_ini = parse_ini_file($repo_path . "/config");
                        if ($parse_ini['bare']) {
                            $this->repo_path = $repo_path;
                            $this->bare = true;
                        }
                    } else {
                        if ($create_new) {
                            $this->repo_path = $repo_path;
                            if ($_init) {
                                $this->run('init');
                            }
                        } else {
                            throw new Exception(
                                '"' . $repo_path . '" is not a git repository'
                            );
                        }
                    }
                } else {
                    throw new Exception(
                        '"' . $repo_path . '" is not a directory'
                    );
                }
            } else {
                if ($create_new) {
                    if ($parent = realpath(dirname($repo_path))) {
                        mkdir($repo_path);
                        $this->repo_path = $repo_path;
                        if ($_init) {
                            $this->run('init');
                        }
                    } else {
                        throw new Exception(
                            'cannot create repository in non-existent directory'
                        );
                    }
                } else {
                    throw new Exception('"' . $repo_path . '" does not exist');
                }
            }
        }
    }

    /**
     * Get the path to the git repo directory (eg. the ".git" directory)
     *
     * @access public
     * @return string
     */
    public function git_directory_path()
    {
        return $this->bare ? $this->repo_path : $this->repo_path . "/.git";
    }

    /**
     * Tests if git is installed
     *
     * @access  public
     * @return  bool
     */
    public function test_git()
    {
        $descriptorspec = array(
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w')
        );
        $pipes = array();
        // Security (SEC-EXEC): argv array, so no shell ever parses the binary
        // path; a binary that cannot be started is "no git", as 127 was
        $resource = @proc_open(array((string) Git::get_bin()), $descriptorspec, $pipes);
        if (!is_resource($resource)) {
            return false;
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        $status = trim(proc_close($resource));
        return $status != 127;
    }

    /**
     * Run a command in the git repository
     *
     * Accepts a command to run
     *
     * @access  protected
     * @param   string|array  command to run
     * @return  string
     */
    // Parity note (B2): git failures are intentionally swallowed here by
    // default ($skip_fail = true). run()/run_args() never override it, so a
    // failing git subcommand returns empty stdout with no exception. This is
    // the resilient-default behavior matching the NodeJS backend, where
    // gitCommit/gitRevert/gitPush/gitSetRemote all wrap their git calls in
    // try/catch and return true regardless. If a caller ever needs failure
    // visibility (e.g. reset() on a missing 'origin' remote), a runStrict()
    // variant should be added to both backends in a coordinated change.
    protected function run_command($command, $skip_fail = true)
    {
        // Security (SEC-EXEC): argv arrays only (run_args builds them); a
        // string here would be handed to a shell
        if (!is_array($command)) {
            return '';
        }
        $descriptorspec = array(
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w')
        );
        $pipes = array();
        /* Depending on the value of variables_order, $_ENV may be empty.
         * In that case, we have to explicitly set the new variables with
         * putenv, and call proc_open with env=null to inherit the reset
         * of the system.
         *
         * This is kind of crappy because we cannot easily restore just those
         * variables afterwards.
         *
         * If $_ENV is not empty, then we can just copy it and be done with it.
         */
        if (count($_ENV) === 0) {
            $env = null;
            foreach ($this->envopts as $k => $v) {
                putenv(sprintf("%s=%s", $k, $v));
            }
        } else {
            $env = array_merge($_ENV, $this->envopts);
        }
        $cwd = $this->repo_path;
        $resource = proc_open($command, $descriptorspec, $pipes, $cwd, $env);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        $status = trim(proc_close($resource));
        $this->last_failure = (int) $status === 0 ? null : trim($stderr . "\n" . $stdout);
        if ($status && !$skip_fail) {
            throw new Exception($stderr);
        }

        return $stdout;
    }

    /**
     * Run a git command in the git repository
     *
     * Accepts a git command to run
     *
     * @access  public
     * @param   string  command to run
     * @return  string
     */
    public function run($command)
    {
        $command = trim($command);
        if ($command === '') {
            return $this->run_args(array());
        }
        $args = preg_split('/\s+/', $command);
        return $this->run_args($args);
    }

    /**
     * Run a git command in the git repository using argument-safe arrays.
     *
     * Accepts an array of git command arguments.
     *
     * @access  protected
     * @param   array   command arguments to run
     * @return  string
     */
    protected function run_args($args)
    {
        if (!is_array($args)) {
            $args = array($args);
        }
        array_unshift($args, Git::get_bin());
        return $this->run_command($args);
    }
    /**
     * Security (SEC-EXEC): a ref / remote-name / path argument must be a
     * non-empty string that cannot be parsed as a git OPTION (leading '-',
     * e.g. --upload-pack=... / --receive-pack=...) and carries no control
     * characters. Values can originate from site.json (git branch), so they
     * are untrusted. Commands still use argv arrays (no shell).
     */
    public static function isSafeArg($value)
    {
        return is_string($value) && $value !== '' && $value[0] !== '-' &&
            preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }
    /**
     * Security (SEC-EXEC): remote URLs are limited to network transports
     * (https/http/ssh/git schemes, or scp-like user@host:path). This blocks
     * ext:: (runs a command), file:// / fd:: and option-like values.
     */
    public static function isSafeRemoteUrl($url)
    {
        if (!self::isSafeArg($url)) {
            return false;
        }
        return preg_match('#^(https?|ssh|git)://#i', $url) === 1 ||
            preg_match('#^[A-Za-z0-9._-]+@[A-Za-z0-9.-]+:[^:]#', $url) === 1;
    }
    /**
     * Security (SEC-EXEC): returns TRUE when every argument is safe; otherwise logs
     * and returns FALSE so the caller can skip the command. Failures return
     * '' to match this class's swallowed-failure convention (see run_command).
     */
    protected function argsAreSafe(array $values, $command)
    {
        foreach ($values as $value) {
            if (!self::isSafeArg($value)) {
                error_log('HAXcms: refused unsafe git ' . $command . ' argument');
                return false;
            }
        }
        return true;
    }
    /**
     * return the current sha as a string
     */
    public function currentSHA() {
        return str_replace("\n","",$this->run("rev-parse HEAD"));
    }

    /**
     * Runs a 'git status' call
     *
     * Accept a convert to HTML bool
     *
     * @access public
     * @param bool  return string with <br />
     * @return string
     */
    public function status($html = false)
    {
        $msg = $this->run("status");
        if ($html == true) {
            $msg = str_replace("\n", "<br />", $msg);
        }
        return $msg;
    }

    /**
     * Runs a `git add` call
     *
     * Accepts a list of files to add
     *
     * @access  public
     * @param   mixed   files to add
     * @return  string
     */
    public function add($files = "*")
    {
        $args = array('add');
        if (is_array($files)) {
            foreach ($files as $file) {
                $args[] = $file;
            }
        } else {
            $args[] = $files;
        }
        $args[] = '-v';
        return $this->run_args($args);
    }

    /**
     * runs a `git remote add` call
     *
     * Accepts a destination name and url of the remote repo
     */
    public function set_remote($destination, $url)
    {
        if (!$this->argsAreSafe(array($destination), 'remote') || !self::isSafeRemoteUrl($url)) {
            error_log('HAXcms: refused unsafe git remote URL');
            return '';
        }
        return $this->run_args(array('remote', 'add', $destination, $url));
    }

    /**
     * Runs a `git rm` call
     *
     * Accepts a list of files to remove
     *
     * @access  public
     * @param   mixed    files to remove
     * @param   Boolean  use the --cached flag?
     * @return  string
     */
    public function rm($files = "*", $cached = false)
    {
        $args = array('rm');
        if ($cached) {
            $args[] = '--cached';
        }
        if (is_array($files)) {
            foreach ($files as $file) {
                $args[] = $file;
            }
        } else {
            $args[] = $files;
        }
        return $this->run_args($args);
    }

    /**
     * Runs a `git commit` call
     *
     * Accepts a commit message string
     *
     * @access  public
     * @param   string  commit message
     * @param   boolean  should all files be committed automatically (-a flag)
     * @return  string
     */
    public function commit($message = "", $commit_all = true)
    {
        $args = array('commit', '-v', '-m', $message);
        if ($commit_all) {
            array_splice($args, 2, 0, '-a');
        }
        return $this->run_args($args);
    }

    /**
     * Runs a `git clone` call to clone the current repository
     * into a different directory
     *
     * Accepts a target directory
     *
     * @access  public
     * @param   string  target directory
     * @return  string
     */
    public function clone_to($target)
    {
        return $this->run_args(array('clone', '--local', $this->repo_path, $target));
    }

    /**
     * Runs a `git clone` call to clone a different repository
     * into the current repository
     *
     * Accepts a source directory
     *
     * @access  public
     * @param   string  source directory
     * @return  string
     */
    public function clone_from($source)
    {
        return $this->run_args(array('clone', '--local', $source, $this->repo_path));
    }

    /**
     * Runs a `git clone` call to clone a remote repository
     * into the current repository
     *
     * Accepts a source url
     *
     * @access  public
     * @param   string  source url
     * @param   string  reference path
     * @return  string
     */
    public function clone_remote($source, $reference)
    {
        if (!$this->argsAreSafe(array($source), 'clone')) {
            return '';
        }
        $args = array('clone');
        if (is_string($reference) && strlen($reference)) {
            if (!$this->argsAreSafe(array($reference), 'clone')) {
                return '';
            }
            $args[] = '--reference';
            $args[] = $reference;
        }
        $args[] = $source;
        $args[] = $this->repo_path;
        return $this->run_args($args);
    }

    /**
     * Runs a `git clean` call
     *
     * Accepts a remove directories flag
     *
     * @access  public
     * @param   bool    delete directories?
     * @param   bool    force clean?
     * @return  string
     */
    public function clean($dirs = false, $force = false)
    {
        return $this->run(
            "clean" . ($force ? " -f" : "") . ($dirs ? " -d" : "")
        );
    }

    /**
     * Runs a `git branch` call
     *
     * Accepts a name for the branch
     *
     * @access  public
     * @param   string  branch name
     * @return  string
     */
    public function create_branch($branch)
    {
        if (!$this->argsAreSafe(array($branch), 'branch')) {
            return '';
        }
        return $this->run_args(array('branch', $branch));
    }

    /**
     * Runs a `git branch -[d|D]` call
     *
     * Accepts a name for the branch
     *
     * @access  public
     * @param   string  branch name
     * @return  string
     */
    public function delete_branch($branch, $force = false)
    {
        if (!$this->argsAreSafe(array($branch), 'branch')) {
            return '';
        }
        return $this->run_args(array('branch', ($force ? '-D' : '-d'), $branch));
    }

    /**
     * Runs a `git branch` call
     *
     * @access  public
     * @param   bool    keep asterisk mark on active branch
     * @return  array
     */
    public function list_branches($keep_asterisk = false)
    {
        $branchArray = explode("\n", $this->run("branch"));
        foreach ($branchArray as $i => &$branch) {
            $branch = trim($branch);
            if (!$keep_asterisk) {
                $branch = str_replace("* ", "", $branch);
            }
            if ($branch == "") {
                unset($branchArray[$i]);
            }
        }
        return $branchArray;
    }

    /**
     * Lists remote branches (using `git branch -r`).
     *
     * Also strips out the HEAD reference (e.g. "origin/HEAD -> origin/master").
     *
     * @access  public
     * @return  array
     */
    public function list_remote_branches()
    {
        $branchArray = explode("\n", $this->run("branch -r"));
        foreach ($branchArray as $i => &$branch) {
            $branch = trim($branch);
            if ($branch == "" || strpos($branch, 'HEAD -> ') !== false) {
                unset($branchArray[$i]);
            }
        }
        return $branchArray;
    }

    /**
     * Returns name of active branch
     *
     * @access  public
     * @param   bool    keep asterisk mark on branch name
     * @return  string
     */
    public function active_branch($keep_asterisk = false)
    {
        $branchArray = $this->list_branches(true);
        $active_branch = preg_grep("/^\*/", $branchArray);
        reset($active_branch);
        if ($keep_asterisk) {
            return current($active_branch);
        } else {
            return str_replace("* ", "", current($active_branch));
        }
    }

    /**
     * Runs a `git checkout` call
     *
     * Accepts a name for the branch
     *
     * @access  public
     * @param   string  branch name
     * @return  string
     */
    public function checkout($branch)
    {
        if (!$this->argsAreSafe(array($branch), 'checkout')) {
            return '';
        }
        return $this->run_args(array('checkout', $branch));
    }

    /**
     * Runs a `git merge` call
     *
     * Accepts a name for the branch to be merged
     *
     * @access  public
     * @param   string $branch
     * @return  string
     */
    public function merge($branch)
    {
        if (!$this->argsAreSafe(array($branch), 'merge')) {
            return '';
        }
        return $this->run_args(array('merge', $branch, '--no-ff'));
    }

    /**
     * Runs a `git reset` call
     *
     * Accepts a name and remote for the branch to be reset to.
     *
     * @access  public
     * @param   string $branch
     * @param   string $remote
     * @param   boolean $hard
     * @return  string
     */
    public function reset($branch = 'master', $remote = 'origin', $hard = true)
    {
        if (!$this->argsAreSafe(array($branch, $remote), 'reset')) {
            return '';
        }
        $args = array('reset');
        if ($hard) {
            $args[] = '--hard';
        }
        $args[] = $remote . '/' . $branch;
        return $this->run_args($args);
    }

    /**
     * Runs a `git reset --soft HEAD~1` call
     *
     * Revert the last commit for each commit we were told to revert
     * @todo expand to support hash values for specific ones
     *
     * @access  public
     * @param   number $count
     * @return  string
     */
    public function revert($count = 1)
    {
        $counter = 0;
        // Parity note (A9): count < 1 clamps to 1 by design, matching the
        // NodeJS backend's GitPlus.revert (haxcms-nodejs/src/lib/GitPlus.js).
        // revert(0) is therefore NOT a no-op — it rewinds one commit. This is
        // intentional cross-backend parity, not a bug. (The method is named
        // revert but performs `git reset --hard HEAD~1`, not `git revert`; that
        // naming is an API-breaking change to defer.)
        if ($count < 1) {
            $count = 1;
        }
        while ($counter != $count) {
            $this->run("reset --hard HEAD~1");
            $counter++;
        }
        return TRUE;
    }

    /**
     * Runs a git fetch on the current branch
     *
     * @access  public
     * @return  string
     */
    public function fetch()
    {
        return $this->run("fetch");
    }

    /**
     * Add a new tag on the current position
     *
     * Accepts the name for the tag and the message
     *
     * @param string $tag
     * @param string $message
     * @return string
     */
    public function add_tag($tag, $message = null)
    {
        if ($message === null) {
            $message = $tag;
        }
        return $this->run_args(array('tag', '-a', $tag, '-m', $message));
    }

    /**
     * List all the available repository tags.
     *
     * Optionally, accept a shell wildcard pattern and return only tags matching it.
     *
     * @access	public
     * @param	string	$pattern	Shell wildcard pattern to match tags against.
     * @return	array				Available repository tags.
     */
    public function list_tags($pattern = null)
    {
        $args = array('tag', '-l');
        if (is_string($pattern) && strlen($pattern)) {
            $args[] = $pattern;
        }
        $tagArray = explode("\n", $this->run_args($args));
        foreach ($tagArray as $i => &$tag) {
            $tag = trim($tag);
            if ($tag == '') {
                unset($tagArray[$i]);
            }
        }

        return $tagArray;
    }

    /**
     * Push specific branch to a remote
     *
     * Accepts the name of the remote and local branch
     *
     * @param string $remote
     * @param string $branch
     * @return string
     */
    public function push($remote, $branch, $flags = '--tags')
    {
        // $flags are caller-supplied constants; $remote/$branch may come from
        // site.json and must not be parsed as options (e.g. --receive-pack=).
        if (!$this->argsAreSafe(array($remote, $branch), 'push')) {
            return '';
        }
        $args = array('push', $remote, $branch);
        if (is_array($flags)) {
            foreach ($flags as $flag) {
                $args[] = $flag;
            }
        } elseif (is_string($flags) && strlen($flags)) {
            $parts = preg_split('/\s+/', trim($flags));
            foreach ($parts as $part) {
                if ($part !== '') {
                    $args[] = $part;
                }
            }
        }
        return $this->run_args($args);
    }

    /**
     * Pull specific branch from remote
     *
     * Accepts the name of the remote and local branch
     *
     * @param string $remote
     * @param string $branch
     * @return string
     */
    public function pull($remote, $branch)
    {
        if (!$this->argsAreSafe(array($remote, $branch), 'pull')) {
            return '';
        }
        return $this->run_args(array('pull', $remote, $branch));
    }

    /**
     * List log entries.
     *
     * @param string $format
     * @return string
     */
    public function log($format = null)
    {
        if ($format === null) {
            return $this->run('log');
        } else {
            return $this->run_args(array('log', '--pretty=format:' . $format));
        }
    }

    /**
     * Show commit info.
     *
     * @param string $commit
     * @param string $format
     * @return string
     */
    public function show($commit, $format = null)
    {
        if ($format === null) {
            return $this->run_args(array('show', $commit));
        } else {
            return $this->run_args(
                array('show', '--pretty=format:' . $format, $commit)
            );
        }
    }

    /**
     * Sets the project description.
     *
     * @param string $new
     */
    public function set_description($new)
    {
        $path = $this->git_directory_path();
        file_put_contents($path . "/description", $new);
    }

    /**
     * Gets the project description.
     *
     * @return string
     */
    public function get_description()
    {
        $path = $this->git_directory_path();
        return file_get_contents($path . "/description");
    }

    /**
     * Sets custom environment options for calling Git
     *
     * @param string key
     * @param string value
     */
    public function setenv($key, $value)
    {
        $this->envopts[$key] = $value;
    }
}

/* End of file */

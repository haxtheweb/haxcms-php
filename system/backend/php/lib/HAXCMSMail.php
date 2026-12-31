<?php
/**
 * Mail delivery (haxtheweb/issues#3579): one SMTP server for the install, set
 * in system settings, and one way to send through it.
 * Parity with haxcms-nodejs src/lib/mail.js.
 *
 * Security (SEC-MAIL): the rules this file keeps.
 *   - Nothing is sent until someone has set it up.
 *   - On HAXiam only the instance sets it, for everyone, in _iamConfig
 *     ($HAXCMS->config->mail). Nobody there can see, change or override it:
 *     what is in a person's own _config is never read, and no route answers.
 *     It sends what plugins send; HAXcms's own sign-in mail stays off, since
 *     people sign in somewhere else.
 *   - The SMTP password is kept in private system config, never sent back by
 *     any route, and only ever given to the server it was entered for:
 *     changing the server, port or user name forgets it.
 *   - A user name and password never travel over a connection that is not
 *     encrypted, except to this same machine.
 *   - From is the install's own address. A line break in an address, name or
 *     subject is refused, so no header can be added.
 *   - Every link starts with the address saved here, never the request's Host.
 *   - Sending is limited per recipient and for the whole install, and the log
 *     that counts it holds no address, only a keyed hash. What plugins send is
 *     counted apart, so they can never use up the room sign-in links need.
 *   - A plugin's message goes to addresses from its saved settings: its engine
 *     (ctx->mail) checks that, and only hands over plain text.
 *   - A plugin's message that could not be sent is kept in private system
 *     config and tried again by the scheduler, for three days at most and
 *     never more than 200 at a time. HAXcms's own messages are not kept: a
 *     sign-in link expires, and nobody waits for it later.
 */
include_once dirname(__FILE__) . '/AnswerFirst.php';
include_once dirname(__FILE__) . '/HAXCMSReauthentication.php';
include_once dirname(__FILE__) . '/HAXCMSScheduler.php';
include_once dirname(__FILE__) . '/MagicLinkService.php';
include_once dirname(__FILE__) . '/SystemConfigStore.php';
include_once dirname(__FILE__) . '/../vendor/autoload.php';

class HAXCMSMail
{
    const MAIL_KEY = 'mail';
    const SECURITY = array('starttls', 'tls', 'none');
    const TIMEOUT_SECONDS = 15;
    const WINDOW_SECONDS = 900;
    const PER_RECIPIENT = 3;
    const PER_INSTALL = 60;
    // what plugins send, counted apart from HAXcms's own messages
    const PLUGIN_PER_RECIPIENT = 10;
    const PLUGIN_PER_INSTALL = 60;
    // messages from plugins that wait for another try
    const QUEUE_MAX = 200;
    const QUEUE_MS = 259200000;
    const RETRY_MS = 300000;
    const RETRY_MAX_MS = 86400000;
    // a run ends before the scheduler's own limit; the rest goes with the next
    const QUEUE_RUN_SECONDS = 30;
    // the server itself is the trouble: no message gets through
    const SERVER_TROUBLE = array(
        'connect' => 'the mail server could not be reached',
        'tls' => 'the mail server could not be reached over a secure connection',
        'auth' => 'the mail server refused the user name or password',
    );
    const EMAIL = '/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]{1,64}@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/D';
    const HOST = '/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/D';
    // any control character, so also a line break
    const CONTROL = '/[\x00-\x1f\x7f]|\xe2\x80[\xa8\xa9]/';

    const EMPTY_SETTINGS = array(
        'host' => '',
        'port' => 587,
        'security' => 'starttls',
        'username' => '',
        'password' => '',
        'fromAddress' => '',
        'fromName' => '',
        'replyTo' => '',
        'address' => '',
    );

    /** @var callable|null tests put one here, so no test sends real mail */
    public static $capture = null;

    public static function isEmail($value)
    {
        return is_string($value) && strlen($value) <= 254 && preg_match(self::EMAIL, $value) === 1;
    }

    /** Where a person can set mail up, and HAXcms sends mail of its own. */
    public static function isOffered($haxcms)
    {
        return is_object($haxcms) && !MagicLinkService::isHaxiamDeployment($haxcms);
    }

    public static function readSettings($haxcms)
    {
        try {
            $saved = SystemConfigStore::storage($haxcms, 'secret-config')->read(self::MAIL_KEY);
        }
        catch (Exception $e) {
            $saved = null;
        }
        $saved = is_object($saved) ? json_decode((string) json_encode($saved), true) : $saved;
        return is_array($saved) ? array_merge(self::EMPTY_SETTINGS, $saved) : self::EMPTY_SETTINGS;
    }

    /**
     * The settings plugins send with: the saved ones, or on HAXiam the
     * instance's. Null where there are none, or the instance's are not right.
     */
    private static function pluginSettings($haxcms)
    {
        if (self::isOffered($haxcms)) {
            $settings = self::readSettings($haxcms);
            return self::isSetUp($settings) ? $settings : null;
        }
        if (!is_object($haxcms) || empty($haxcms->config->iam) || empty($haxcms->config->mail)) {
            return null;
        }
        $given = json_decode((string) json_encode($haxcms->config->mail), true);
        // the address people edit at, which HAXiam's own config already names
        if (is_array($given) && !isset($given['address']) && defined('IAM_PROTOCOL') && defined('IAM_EMPOWERED') && defined('IAM_BASE_DOMAIN')) {
            $given['address'] = IAM_PROTOCOL . IAM_EMPOWERED . '.' . IAM_BASE_DOMAIN . '/';
        }
        $checked = self::checkSettings($given, self::EMPTY_SETTINGS);
        if (isset($checked['field'])) {
            if (!self::$told) {
                self::$told = true;
                error_log('HAXCMS: the mail setting ' . $checked['field'] . ' in the HAXiam config is not right, so no mail is sent');
            }
            return null;
        }
        return $checked['settings'];
    }

    /** @var bool one line in the log for each request is enough */
    private static $told = false;

    /** Whether a plugin's mail can be sent right now. */
    public static function isAvailableToPlugins($haxcms)
    {
        return self::pluginSettings($haxcms) !== null;
    }

    private static function isSetUp($settings)
    {
        return $settings['host'] !== '' && $settings['fromAddress'] !== '' && $settings['address'] !== '';
    }

    /** Whether mail can be sent right now. */
    public static function isAvailable($haxcms)
    {
        return self::isOffered($haxcms) && self::isSetUp(self::readSettings($haxcms));
    }

    /** The settings as a person sees them: everything but the password. */
    public static function describe($haxcms)
    {
        $settings = self::readSettings($haxcms);
        $hasPassword = $settings['password'] !== '';
        unset($settings['password']);
        $settings['hasPassword'] = $hasPassword;
        $settings['ready'] = self::isOffered($haxcms) && self::isSetUp($settings);
        return $settings;
    }

    /** The install's address as links start with it, or '' when it is not one. */
    private static function cleanAddress($value)
    {
        $url = parse_url($value);
        if (
            !is_array($url) ||
            !isset($url['scheme'], $url['host']) ||
            !in_array(strtolower($url['scheme']), array('http', 'https'), true) ||
            preg_match('/^[A-Za-z0-9.-]+$/D', $url['host']) !== 1 ||
            isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment']) ||
            preg_match('/[\s"<>\\\\?#]/', $value) === 1
        ) {
            return '';
        }
        $scheme = strtolower($url['scheme']);
        $port = isset($url['port']) && $url['port'] !== ($scheme === 'https' ? 443 : 80) ? ':' . $url['port'] : '';
        return $scheme . '://' . strtolower($url['host']) . $port . rtrim(isset($url['path']) ? $url['path'] : '', '/') . '/';
    }

    /**
     * Check what someone wants to save against what is saved.
     * @return array 'settings', or 'field': the one that is wrong
     */
    public static function checkSettings($input, $current)
    {
        $given = is_array($input) ? $input : array();
        $text = function ($name, $max) use ($given, $current) {
            $value = array_key_exists($name, $given) ? $given[$name] : $current[$name];
            return is_string($value) && preg_match('//u', $value) === 1 &&
                strlen($value) <= $max && preg_match(self::CONTROL, $value) !== 1
                ? trim($value)
                : null;
        };
        $port = array_key_exists('port', $given) ? $given['port'] : $current['port'];
        $next = array(
            'host' => $text('host', 253),
            'port' => is_int($port) || (is_string($port) && preg_match('/^[0-9]{1,5}$/D', $port) === 1) ? (int) $port : 0,
            'security' => $text('security', 16),
            'username' => $text('username', 254),
            'fromAddress' => $text('fromAddress', 254),
            'fromName' => $text('fromName', 120),
            'replyTo' => $text('replyTo', 254),
            'address' => $text('address', 500),
        );
        if ($next['host'] === null || preg_match(self::HOST, $next['host']) !== 1) {
            return array('field' => 'host');
        }
        if ($next['port'] < 1 || $next['port'] > 65535) {
            return array('field' => 'port');
        }
        if (!in_array($next['security'], self::SECURITY, true)) {
            return array('field' => 'security');
        }
        if ($next['username'] === null) {
            return array('field' => 'username');
        }
        if (!self::isEmail($next['fromAddress'])) {
            return array('field' => 'fromAddress');
        }
        if ($next['fromName'] === null) {
            return array('field' => 'fromName');
        }
        if ($next['replyTo'] !== '' && !self::isEmail($next['replyTo'])) {
            return array('field' => 'replyTo');
        }
        $next['address'] = self::cleanAddress((string) $next['address']);
        if ($next['address'] === '') {
            return array('field' => 'address');
        }
        // the saved password only ever goes to the server it was entered for
        $sameServer = $next['host'] === $current['host'] &&
            $next['port'] === $current['port'] &&
            $next['username'] === $current['username'];
        $typed = isset($given['password']) && is_string($given['password']) ? $given['password'] : '';
        if (strlen($typed) > 1024 || strpos($typed, "\0") !== false || preg_match('//u', $typed) !== 1) {
            return array('field' => 'password');
        }
        $next['password'] = $typed !== '' ? $typed : ($sameServer ? $current['password'] : '');
        if ($next['username'] === '') {
            $next['password'] = '';
        }
        elseif ($next['password'] === '') {
            return array('field' => 'password');
        }
        if (
            $next['security'] === 'none' &&
            $next['username'] !== '' &&
            !in_array(strtolower($next['host']), array('localhost', '127.0.0.1'), true)
        ) {
            return array('field' => 'security');
        }
        return array('settings' => $next);
    }

    public static function saveSettings($haxcms, $settings)
    {
        SystemConfigStore::storage($haxcms, 'secret-config')->write(self::MAIL_KEY, $settings);
    }

    /** Stop sending mail, and forget the server and what was waiting for it. */
    public static function clearSettings($haxcms)
    {
        foreach (self::queued($haxcms) as $name) {
            @unlink(self::queueFolder($haxcms) . '/' . $name);
        }
        SystemConfigStore::storage($haxcms, 'secret-config')->write(self::MAIL_KEY, new stdClass());
    }

    public static function getLogPath($haxcms)
    {
        return dirname(HAXCMSReauthentication::getStorePath($haxcms)) . '/mailLog.json';
    }

    /**
     * Count one message of a kind to a recipient, or say no.
     * Security (SEC-MAIL, SEC-RATELIMIT): a log that can't be read or written
     * says no.
     */
    private static function takeTurn($haxcms, $kind, $to)
    {
        $plugin = $kind === 'plugin';
        $seconds = time();
        $who = rtrim(strtr(base64_encode(hash_hmac(
            'sha256',
            "haxcms-mail-log\n" . $kind . "\n" . strtolower($to),
            $haxcms->privateKey . $haxcms->salt,
            true
        )), '+/', '-_'), '=');
        try {
            return HAXCMSReauthentication::withStoreLock($haxcms, function () use ($haxcms, $seconds, $who, $plugin) {
                $path = self::getLogPath($haxcms);
                $sent = array();
                if (file_exists($path)) {
                    $parsed = json_decode((string) @file_get_contents($path), true);
                    if (!is_array($parsed) || !isset($parsed['sent']) || !is_array($parsed['sent'])) {
                        return false;
                    }
                    $sent = $parsed['sent'];
                }
                $recent = array();
                $alike = 0;
                $mine = 0;
                foreach ($sent as $one) {
                    if (is_array($one) && isset($one['at'], $one['who']) && is_int($one['at']) && $one['at'] > $seconds - self::WINDOW_SECONDS) {
                        $recent[] = $one;
                        $alike += !empty($one['plugin']) === $plugin ? 1 : 0;
                        $mine += $one['who'] === $who ? 1 : 0;
                    }
                }
                if (
                    $alike >= ($plugin ? self::PLUGIN_PER_INSTALL : self::PER_INSTALL) ||
                    $mine >= ($plugin ? self::PLUGIN_PER_RECIPIENT : self::PER_RECIPIENT)
                ) {
                    return false;
                }
                $recent[] = array('at' => $seconds, 'who' => $who) + ($plugin ? array('plugin' => true) : array());
                ConfigStorage::writeFileAtomic($path, json_encode(array('sent' => $recent)), 0600, 0700);
                return true;
            });
        }
        catch (Exception $e) {
            return false;
        }
    }

    private static function escape($value)
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * What HAXcms writes in a language: mail-messages/<code>.json, the same
     * files as haxcms-nodejs src/lib/mailMessages. {name} is filled in as plain
     * text; a line that is only {link} becomes a link in the HTML part. The
     * registry names the file, so what a request sends never becomes part of a
     * path.
     * @return array|null code, dir, messages
     */
    private static function inLanguage($language)
    {
        include_once dirname(__FILE__) . '/LanguageRegistry.php';
        $tag = is_string($language) ? trim($language) : '';
        if ($tag === '' || strlen($tag) > 35) {
            return null;
        }
        $found = HAXCMSLanguageRegistry::getLanguage($tag) ?: HAXCMSLanguageRegistry::getLanguage(preg_split('/[-_]/', $tag)[0]);
        $code = $found ? (string) (isset($found['locale']) ? $found['locale'] : $found['code']) : '';
        $file = dirname(__FILE__) . '/mail-messages/' . $code . '.json';
        if ($code === '' || !is_file($file)) {
            return null;
        }
        return array(
            'code' => $code,
            'dir' => isset($found['dir']) && $found['dir'] === 'rtl' ? 'rtl' : 'ltr',
            'messages' => json_decode((string) file_get_contents($file), true),
        );
    }

    /**
     * The language to write to whoever sent this request in: the first one in
     * its Accept-Language that HAXcms has, else English. The workbench sends
     * the language it is shown in; anything else sends its browser's.
     */
    public static function requestLanguage()
    {
        $header = isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) && is_string($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? $_SERVER['HTTP_ACCEPT_LANGUAGE'] : '';
        foreach (array_slice(explode(',', substr($header, 0, 500)), 0, 20) as $tag) {
            $found = self::inLanguage(explode(';', $tag)[0]);
            if ($found !== null) {
                return $found['code'];
            }
        }
        return 'en';
    }

    /** One of the messages in mail-messages/, filled in; English when there is no such language. */
    public static function compose($kind, $values, $language = 'en')
    {
        $in = self::inLanguage($language) ?: self::inLanguage('en');
        $messages = $in['messages'];
        $replace = array();
        foreach ($values as $name => $value) {
            $replace['{' . $name . '}'] = (string) $value;
        }
        $text = array();
        $html = array();
        foreach ($messages[$kind]['lines'] as $line) {
            $filled = strtr($line, $replace);
            $escaped = self::escape($filled);
            $text[] = $filled;
            if ($line === '{link}') {
                $html[] = '<p><a href="' . $escaped . '">' . $escaped . '</a></p>';
            }
            elseif ($line === '{code}') {
                $html[] = '<p style="font-size:28px;font-weight:bold;letter-spacing:4px">' . $escaped . '</p>';
            }
            else {
                $html[] = '<p>' . $escaped . '</p>';
            }
        }
        $subject = strtr($messages[$kind]['subject'], $replace);
        return array(
            'subject' => $subject,
            'text' => implode("\n\n", $text) . "\n",
            'html' => self::page($subject, implode('', $html), $language),
        );
    }

    private static function page($subject, $body, $language)
    {
        $in = self::inLanguage($language) ?: array('code' => 'en', 'dir' => 'ltr');
        return '<!doctype html><html lang="' . $in['code'] . '" dir="' . $in['dir'] . '"><head><meta charset="utf-8"><title>' . self::escape($subject) .
            '</title></head><body style="font-family:sans-serif;font-size:16px;line-height:1.5">' . $body . '</body></html>';
    }

    /**
     * A plugin's message: its text as it is, and an HTML part made from it. An
     * empty line starts a paragraph; a line that is only a web address is a link.
     */
    public static function composeText($subject, $text, $language = 'en')
    {
        $html = '';
        foreach (preg_split('/\n{2,}/', trim($text, "\n")) as $paragraph) {
            $lines = array();
            foreach (explode("\n", $paragraph) as $line) {
                $escaped = self::escape($line);
                $lines[] = preg_match('/^https?:\/\/[\x21-\x7e]+$/D', $line) === 1 ? '<a href="' . $escaped . '">' . $escaped . '</a>' : $escaped;
            }
            $html .= '<p>' . implode('<br>', $lines) . '</p>';
        }
        return array('subject' => $subject, 'text' => trim($text, "\n") . "\n", 'html' => self::page($subject, $html, $language));
    }

    private static function deliver($settings, $message)
    {
        if (is_callable(self::$capture)) {
            call_user_func(self::$capture, $message, $settings);
            return;
        }
        $transport = new \Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport(
            $settings['host'],
            $settings['port'],
            $settings['security'] === 'tls'
        );
        $transport->setAutoTls($settings['security'] === 'starttls');
        $transport->setRequireTls($settings['security'] === 'starttls');
        $stream = $transport->getStream();
        if ($stream instanceof \Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream) {
            $stream->setTimeout(self::TIMEOUT_SECONDS);
        }
        if ($settings['username'] !== '') {
            $transport->setUsername($settings['username']);
            $transport->setPassword($settings['password']);
        }
        $email = (new \Symfony\Component\Mime\Email())
            ->from(new \Symfony\Component\Mime\Address($message['from']['address'], $message['from']['name']))
            ->to(new \Symfony\Component\Mime\Address($message['to']))
            ->subject($message['subject'])
            ->text($message['text'])
            ->html($message['html']);
        if ($message['replyTo'] !== '') {
            $email->replyTo(new \Symfony\Component\Mime\Address($message['replyTo']));
        }
        $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
        try {
            $transport->send($email);
        }
        finally {
            $transport->stop();
        }
    }

    // what went wrong, in one word, with nothing of the server's own answer
    private static function reasonFor($error)
    {
        $text = $error->getMessage();
        if (stripos($text, 'authenticat') !== false || in_array($error->getCode(), array(530, 534, 535, 538), true)) {
            return 'auth';
        }
        if (preg_match('/TLS|SSL|certificate/i', $text) === 1) {
            return 'tls';
        }
        if ($error instanceof \Symfony\Component\Mailer\Exception\UnexpectedResponseException && $error->getCode() >= 400) {
            return 'refused';
        }
        return 'connect';
    }

    /** How the person's site is named in a message: its host and path. */
    private static function siteLabel($address)
    {
        return rtrim(preg_replace('/^https?:\/\//', '', $address), '/');
    }

    /**
     * Send one of the messages in mail-messages/. Never throws.
     * @param string $kind signIn | verify | test
     * @param string $to one address, from saved config or an account
     * @param array|callable $values what the message fills in; a function is
     *   only called once the message may be sent
     * @param string $language what to write it in (requestLanguage)
     * @return array ok, and reason: '' | off | recipient | limit | auth | tls |
     *   refused | connect
     */
    public static function send($haxcms, $kind, $to, $values = array(), $language = 'en')
    {
        $settings = self::readSettings($haxcms);
        if (!self::isOffered($haxcms) || !self::isSetUp($settings)) {
            return array('ok' => false, 'reason' => 'off');
        }
        if (!self::isEmail($to)) {
            return array('ok' => false, 'reason' => 'recipient');
        }
        if (!self::takeTurn($haxcms, $kind, $to)) {
            return array('ok' => false, 'reason' => 'limit');
        }
        return self::hand($settings, function ($site) use ($kind, $values, $language) {
            $filled = is_callable($values) ? call_user_func($values) : $values;
            return self::compose($kind, array_merge(array('site' => $site), $filled), $language);
        }, $to);
    }

    /** Give one message to the server. Never throws. */
    private static function hand($settings, $compose, $to, $replyTo = '')
    {
        $site = self::siteLabel($settings['address']);
        try {
            $message = call_user_func($compose, $site);
            if (preg_match(self::CONTROL, $message['subject']) === 1) {
                return array('ok' => false, 'reason' => 'refused');
            }
            self::deliver($settings, array_merge($message, array(
                'from' => array(
                    'name' => $settings['fromName'] !== '' ? $settings['fromName'] : $site,
                    'address' => $settings['fromAddress'],
                ),
                'to' => $to,
                'replyTo' => $replyTo !== '' ? $replyTo : $settings['replyTo'],
            )));
            return array('ok' => true, 'reason' => '');
        }
        catch (Throwable $e) {
            $reason = self::reasonFor($e);
            error_log('HAXCMS: a message could not be sent (' . $reason . ')');
            // a 4xx answer means not now, such as a mailbox that is full
            $notNow = $reason === 'refused' && $e->getCode() < 500;
            return array('ok' => false, 'reason' => $reason) + ($notNow ? array('notNow' => true) : array());
        }
    }

    /**
     * A site's address on this install, or the install's own ($name null): from
     * the mail settings, never the request. '' when mail is not set up. One
     * site at the web root (Docker, or a site.json beside HAXcms) has no
     * folder in its address. On HAXiam a person's name comes first.
     */
    public static function siteAddress($haxcms, $name = null)
    {
        $settings = self::pluginSettings($haxcms);
        $address = $settings === null ? '' : $settings['address'];
        if ($address !== '' && !self::isOffered($haxcms)) {
            // users/<name>: true at any address, also a site's own domain
            $address .= basename(dirname(HAXCMS_ROOT)) === 'users' ? rawurlencode(basename(HAXCMS_ROOT)) . '/' : '';
        }
        return $address === '' || $name === null || $name === '' ||
            isset($GLOBALS['HAXcmsInDocker']) || is_file(HAXCMS_ROOT . '/site.json')
            ? $address
            : $address . (isset($haxcms->sitesDirectory) ? $haxcms->sitesDirectory : '_sites') . '/' . rawurlencode($name) . '/';
    }

    /** @var array messages plugins handed over in this request */
    private static $later = array();
    private static $waiting = false;

    /**
     * Send a plugin's message once this request has been answered.
     * @param array $message plugin, to, subject, text, replyTo; checked by the
     *   plugin engine (spec/13 section 4b), checked again here
     */
    public static function sendLater($haxcms, $message)
    {
        self::$later[] = array($haxcms, $message);
        if (!self::$waiting) {
            self::$waiting = true;
            register_shutdown_function(array(self::class, 'sendWaiting'));
        }
    }

    /**
     * Send what is waiting. The person is answered first; a server that can't
     * be reached is tried once, not once for each message.
     */
    public static function sendWaiting()
    {
        self::$waiting = false;
        $later = self::$later;
        self::$later = array();
        if (count($later) > 0 && self::$capture === null) {
            HAXCMSAnswerFirst::finish();
        }
        $down = false;
        foreach ($later as $one) {
            list($haxcms, $message) = $one;
            if ($down) {
                self::queue($haxcms, $message);
                continue;
            }
            $r = self::sendForPlugin($haxcms, $message);
            $down = isset(self::SERVER_TROUBLE[$r['reason']]);
            if (!$r['ok']) {
                self::logNotSent($message, $r['reason'], self::canWait($r) && self::queue($haxcms, $message));
            }
        }
    }

    private static function logNotSent($message, $reason, $waits)
    {
        error_log('HAXCMS: a message from the plugin ' . preg_replace('/[^a-z0-9-]/', '', (string) $message['plugin']) .
            ' was not sent (' . $reason . ')' . ($waits ? ' and will be tried again' : ''));
    }

    /** Whether another try can help. */
    private static function canWait($answer)
    {
        return isset(self::SERVER_TROUBLE[$answer['reason']]) || $answer['reason'] === 'limit' || !empty($answer['notNow']);
    }

    private static function queueFolder($haxcms)
    {
        return dirname(HAXCMSReauthentication::getStorePath($haxcms)) . '/mailQueue';
    }

    /** The files of the messages that wait, the oldest first. */
    private static function queued($haxcms)
    {
        $folder = self::queueFolder($haxcms);
        return is_dir($folder) ? array_values(preg_grep('/^\d{13}-[0-9a-f]{16}\.json$/D', scandir($folder) ?: array())) : array();
    }

    private static function now()
    {
        return HAXCMSScheduler::$clock !== null ? (int) call_user_func(HAXCMSScheduler::$clock) : (int) floor(microtime(true) * 1000);
    }

    private static function isOver($name, $now)
    {
        return $now - (int) substr($name, 0, 13) > self::QUEUE_MS;
    }

    /** @var int messages kept in this request */
    private static $inOrder = 0;

    /** Keep a message for the scheduler to try again. @return bool whether it was kept */
    private static function queue($haxcms, $message)
    {
        $folder = self::queueFolder($haxcms);
        $now = self::now();
        try {
            $waiting = 0;
            foreach (self::queued($haxcms) as $name) {
                if (self::isOver($name, $now)) {
                    @unlink("$folder/$name");
                }
                else {
                    $waiting++;
                }
            }
            if ($waiting >= self::QUEUE_MAX) {
                error_log('HAXCMS: too many messages are waiting to be sent');
                return false;
            }
            // messages of the same moment stay in order
            $order = sprintf('%08x', ++self::$inOrder);
            ConfigStorage::writeFileAtomic("$folder/$now-$order" . bin2hex(random_bytes(4)) . '.json', json_encode(array('message' => $message), JSON_INVALID_UTF8_SUBSTITUTE), 0600, 0700);
        }
        catch (Exception $e) {
            return false;
        }
        // the scheduler learns that there is something to do
        HAXCMSScheduler::changed($haxcms->configDirectory);
        return true;
    }

    /** Whether a message from a plugin waits for another try. */
    public static function hasQueued($haxcms)
    {
        return count(self::queued($haxcms)) > 0;
    }

    /**
     * Try the messages that wait again. For the scheduler: throws when the
     * server is the trouble, so it is asked again after 5 minutes, then 15, 45
     * and so on, and an administrator sees why. A message for one mailbox that
     * said not now waits as long on its own.
     */
    public static function sendQueued($haxcms)
    {
        $folder = self::queueFolder($haxcms);
        $now = self::now();
        $started = microtime(true);
        foreach (self::queued($haxcms) as $name) {
            if (microtime(true) - $started > self::QUEUE_RUN_SECONDS) {
                return;
            }
            $file = "$folder/$name";
            $kept = json_decode((string) @file_get_contents($file), true);
            $message = isset($kept['message']) && is_array($kept['message']) ? $kept['message'] : null;
            if ($message === null || self::isOver($name, $now)) {
                if ($message !== null) {
                    self::logNotSent($message, 'after three days', false);
                }
                @unlink($file);
                continue;
            }
            if (isset($kept['next']) && $kept['next'] > $now) {
                continue;
            }
            $r = self::sendForPlugin($haxcms, $message);
            if (isset(self::SERVER_TROUBLE[$r['reason']])) {
                throw new RuntimeException(self::SERVER_TROUBLE[$r['reason']]);
            }
            if ($r['reason'] === 'limit' || $r['reason'] === 'off') {
                // the next run
                continue;
            }
            if (!empty($r['notNow'])) {
                $tries = (isset($kept['tries']) ? $kept['tries'] : 0) + 1;
                $wait = (int) min(self::RETRY_MS * pow(3, min($tries, 10) - 1), self::RETRY_MAX_MS);
                ConfigStorage::writeFileAtomic($file, json_encode(array('message' => $message, 'tries' => $tries, 'next' => $now + $wait)), 0600, 0700);
                continue;
            }
            if (!$r['ok']) {
                self::logNotSent($message, $r['reason'], false);
            }
            @unlink($file);
        }
    }

    /** One message of a plugin's, now. Never throws. Answers as send() does. */
    public static function sendForPlugin($haxcms, $message)
    {
        $settings = self::pluginSettings($haxcms);
        if ($settings === null) {
            return array('ok' => false, 'reason' => 'off');
        }
        if (!self::isEmail($message['to']) || ($message['replyTo'] !== '' && !self::isEmail($message['replyTo']))) {
            return array('ok' => false, 'reason' => 'recipient');
        }
        if (!self::takeTurn($haxcms, 'plugin', $message['to'])) {
            return array('ok' => false, 'reason' => 'limit');
        }
        return self::hand($settings, function () use ($message) {
            return self::composeText($message['subject'], $message['text'], isset($message['language']) ? $message['language'] : 'en');
        }, $message['to'], $message['replyTo']);
    }
}

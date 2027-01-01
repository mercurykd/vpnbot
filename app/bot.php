<?php

class Bot
{
    public $input;
    public $adguard;
    public $update;
    public $ip;
    public $limit;
    public $key;
    public $file;
    public $dns;
    public $mtu;
    public $reg;
    public $pool;
    // compose-сервисы, логи которых ищет IP-бан (searchIp)
    public $logServices = [];
    // кеш логов контейнеров в рамках одного запроса: [ключ => [текст, время]]
    public $logCache = [];
    // кеш размера тома Loki: [время, байты|null] — /system/df не дёргаем на каждый рендер меню
    public $lokiSize = [];
    public $hwid;
    public $api;
    public $clients;
    public $clients1;
    public $pac;
    public $i18n;
    public $language;
    public $selfupdate;
    public $last;
    public $dontshowcron;
    public $input_raw;
    // инстанс wireguard (0/1) больше не хранится в объекте: он передаётся явно,
    // иначе в long-polling процессе он «залипает» между апдейтами (см. wgInstance()).
    public $time;
    public $time2;
    public $time3;
    public $time_xray_stats;
    public $admin;
    public $ports;
    public $containers = [];
    // тег sing-box селектора для внешних аутбаундов, правила переключаются в конце генерации
    public $extPending = [];
    // карта "ссылка внешнего аутбаунда => тег/имя в текущем конфиге" (для маршрутов по спискам)
    public $extTags = [];
    // кеш трейса WARP: меню не ждёт сеть на каждый рендер, сбрасывается при warp on/off
    public $warpTraceCache = [];

    public function __construct($key, $i18n)
    {
        $api = getenv('TELEGRAM_API') ?: 'api.telegram.org';
        $this->key      = $key;
        $this->api      = "https://$api/bot$key/";
        $this->file     = "https://$api/file/bot$key/";
        $this->clients  = '/config/clients.json';
        $this->clients1 = '/config/clients1.json';
        $this->pac      = '/config/pac.json';
        $this->ip       = getenv('IP');
        $this->i18n     = $i18n;
        $this->language = ($this->getPacConf()['language'] ?? '') ?: 'en';
        $this->dns      = '1.1.1.1, 8.8.8.8';
        $this->mtu      = 1350;
        $this->limit    = $this->paginateLimit();
        $this->adguard  = '/config/AdGuardHome.yaml';
        $this->update   = '/update/json';
        $this->hwid     = '/config/hwid.json';
        $this->logServices = [
            'up',
            'ng',
            'xr',
            'ad',
            'tg',
            'hy',
            'dnstt',
            'call',
            'turn',
            'ss',
            'proxy',
            'wp',
            'oc',
            'np',
        ];
        $this->reg = '~' . implode('|', [
            'GET / HTTP',
            'GET /favicon.ico HTTP',
            preg_quote($this->getHashBot(1))
        ]) . '~';
        $this->ports = [
            'hy'    => '443/udp',
            'wg'    => '51820/udp',
            'wg1'   => '51820/udp',
            'ss'    => '8388',
            'tg'    => '443',
            'ad'    => '853',
            'dnstt' => '53/udp',
            'turn'  => '56000/udp',
        ];
    }

    // лимит строк на страницу (Settings -> pagination). Читается на каждом апдейте:
    // в long-polling процессе объект живёт между апдейтами, и значение, прочитанное
    // один раз в конструкторе, применялось только после рестарта контейнера.
    // 100 кнопок в клавиатуре — предел телеграма, поэтому больше 25 смысла нет.
    public function paginateLimit(?array $pac = null): int
    {
        $pac = $pac ?? $this->getPacConf();
        return max(1, min(25, (int) ($pac['limitpage'] ?? 0) ?: 5));
    }

    public function input($data = false)
    {
        $this->admin     = false;
        $this->input_raw = $input = $data ?: json_decode(file_get_contents('php://input'), true);
        $this->input     = [
            'message'           => $input['callback_query']['message']['text'] ?? $input['message']['text'] ?? $input['channel_post']['text'] ?? '',
            'message_id'        => $input['callback_query']['message']['message_id'] ?? $input['message']['message_id'] ?? $input['channel_post']['message_id'],
            'chat'              => $input['message']['chat']['id'] ?? $input['callback_query']['message']['chat']['id'] ?? $input['channel_post']['chat']['id'] ?? $input['my_chat_member']['chat']['id'],
            'from'              => $input['message']['from']['id'] ?? $input['inline_query']['from']['id'] ?? $input['callback_query']['from']['id'] ?? $input['channel_post']['chat']['id'] ?? $input['my_chat_member']['from']['id'],
            'username'          => $input['message']['from']['username'] ?? $input['inline_query']['from']['username'] ?? $input['callback_query']['from']['username'],
            'query'             => $input['inline_query']['query'] ?? '',
            'inlid'             => $input['inline_query']['id'] ?? '',
            'group'             => !empty($input['message']['chat']['type']) && 'group' == $input['message']['chat']['type'],
            'sticker_id'        => $input['message']['sticker']['file_id'] ?? false,
            'channel'           => !empty($input['channel_post']['message_id']),
            'callback'          => $input['callback_query']['data'] ?? false,
            'callback_id'       => $input['callback_query']['id'] ?? false,
            'photo'             => $input['message']['photo'] ?? false,
            'file_name'         => $input['message']['document']['file_name'] ?? false,
            'file_id'           => $input['message']['document']['file_id'] ?? false,
            'caption'           => $input['message']['caption'] ?? false,
            'reply'             => $input['message']['reply_to_message']['message_id'] ?? false,
            'reply_from'        => $input['message']['reply_to_message']['from']['id'] ??  $input['callback_query']['message']['reply_to_message']['from']['id'] ?? false,
            'reply_text'        => $input['message']['reply_to_message']['text'] ?? false,
            'new_member_id'     => $input['my_chat_member']['new_chat_member']['user']['id'] ?? false,
            'new_member_status' => $input['my_chat_member']['new_chat_member']['status'] ?? false,
        ];
        // язык и пагинацию перечитываем на каждом апдейте: в long-polling (init.php ->
        // polling) объект не пересоздаётся, и значение из конструктора «залипало» —
        // смена pagination применялась только после рестарта контейнера
        $pac            = $this->getPacConf();
        $this->language = ($pac['language'] ?? '') ?: 'en';
        $this->limit    = $this->paginateLimit($pac);
        $this->auth();
        if ($this->admin) {
            $this->session();
            $this->action();
        }
        $this->callbackCheck();
    }

    public function auth()
    {
        $file = __DIR__ . '/config.php';
        require $file;
        if (empty($c['admin'])) {
            $c['admin'] = [$this->input['from']];
            file_put_contents($file, "<?php\n\n\$c = " . var_export($c, true) . ";\n");
        } elseif (!is_array($c['admin'])) {
            $c['admin'] = [$c['admin']];
            file_put_contents($file, "<?php\n\n\$c = " . var_export($c, true) . ";\n");
        }
        if (in_array($this->input['from'], $c['admin'])) {
            $this->admin = true;
        }
    }

    public function callbackCheck()
    {
        if (empty($this->callback) && !empty($this->input['callback_id'])) {
            $this->answer($this->input['callback_id'], $GLOBALS['debug'] ? $this->input['callback'] : false);
        }
    }

    public function session()
    {
        session_id($this->input['from']);
        @session_start();
        if (!empty($_SESSION['reply'])) {
            if (empty($this->input['reply'])) {
                foreach ($_SESSION['reply'] as $k => $v) {
                    $this->delete($this->input['chat'], $k);
                }
                unset($_SESSION['reply']);
            }
        }
    }

    public function sd($var, $log = false, $json = false, $raw = false)
    {
        if ($log) {
            // отладочный дамп теперь идёт в stderr процесса (docker -> Vector -> Loki),
            // файла /logs/debug больше нет
            if ($json) {
                error_log((string) json_encode($var, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } elseif ($raw) {
                error_log((string) $var);
            } else {
                error_log(var_export($var, true));
            }
        } else {
            $this->send($this->input['chat'], var_export($var, true), $this->input['message_id']);
        }
    }

    public function action()
    {
        switch (true) {
            // запуск бота в чате: сначала виджет нагрузки (его дальше обновляет cron), затем меню.
            // force: /start — ручное действие, пробуем отправить виджет даже после недавней ошибки api
            case preg_match('~^/start$~', $this->input['message'], $m):
                $this->sendMetricsWidget(true);
                $this->menu();
                break;
            // смена айпи сервера
            case preg_match('~^/menu$~', $this->input['message'], $m):
            case preg_match('~^/menu$~', $this->input['callback'], $m):
            case preg_match('~^/menu (?P<type>addpeer) (?P<arg>(?:-)?\d+)$~', $this->input['callback'], $m):
            case preg_match('~^/menu (?P<type>wg) (?P<arg>(?:-)?\d+)$~', $this->input['callback'], $m):
            case preg_match('~^/menu (?P<type>client) (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
            case preg_match('~^/menu (?P<type>pac|adguard|config|ss|lang|oc|naive|mirror|update|hy)$~', $this->input['callback'], $m):
                $this->menu(type: $m['type'] ?? false, arg: $m['arg'] ?? false);
                break;
            case preg_match('~^/changeWG (\d+)$~', $this->input['callback'], $m):
                $this->changeWG($m[1]);
                break;
            case preg_match('~^/changeTransport(?: (\w+))?$~', $this->input['callback'], $m):
                $this->changeTransport($m[1] ?? false);
                break;
            case preg_match('~^/mirror$~', $this->input['message'], $m):
                $this->menu('mirror');
                break;
            case preg_match('~^/mainOutbound$~', $this->input['callback'], $m):
                $this->mainOutbound();
                break;
            case preg_match('~^/addHop$~', $this->input['callback'], $m):
                $this->addHop();
                break;
            case preg_match('~^/importIps (.+)$~', $this->input['callback'], $m):
                $this->importIps($m[1]);
                break;
            case preg_match('~^/setAsVlessTransport (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->setAsVlessTransport(...explode('_', $m['arg']));
                break;
            case preg_match('~^/switchBanIp$~', $this->input['callback'], $m):
                $this->switchBanIp();
                break;
            case preg_match('~^/switchMonthlyStats$~', $this->input['callback'], $m):
                $this->switchMonthlyStats();
                break;
            case preg_match('~^/setIpLimit$~', $this->input['callback'], $m):
                $this->setIpLimit();
                break;
            case preg_match('~^/hwidLimit$~', $this->input['callback'], $m):
                $this->hwidLimit();
                break;
            case preg_match('~^/toggleHwidLimit(?: (\w+))?$~', $this->input['callback'], $m):
                $this->toggleHwidLimit($m[1] ?? null);
                break;
            case preg_match('~^/setHwidDevices(?: (\w+))?$~', $this->input['callback'], $m):
                $this->setHwidDevices($m[1] ?? null);
                break;
            case preg_match('~^/changePort(?: (\w+))?$~', $this->input['callback'], $m):
                $this->changePort($m[1] ?? null);
                break;
            case preg_match('~^/hwidUser (\d+)(?:_(\d+))?$~', $this->input['callback'], $m):
                $this->hwidUser($m[1], $m[2] ?? 0);
                break;
            case preg_match('~^/hwidUserToggle (\d+)$~', $this->input['callback'], $m):
                $this->hwidUserToggle($m[1]);
                break;
            case preg_match('~^/hwidUserDefault (\d+)$~', $this->input['callback'], $m):
                $this->hwidUserDefault($m[1]);
                break;
            case preg_match('~^/setHwidUserLimit (\d+)$~', $this->input['callback'], $m):
                $this->setHwidUserLimit($m[1]);
                break;
            case preg_match('~^/hwidUserDel (\d+)_(\d+) (.+)$~', $this->input['callback'], $m):
                $this->hwidUserDel($m[1], $m[2], $m[3]);
                break;
            case preg_match('~^/searchLogs (.+)$~', $this->input['message'], $m):
                $this->searchLogs($m[1]);
                break;
            case preg_match('~^/searchLogs (.+?)(?:\s(.+?))?(?:\s(.+?))?(?:\s(.+?))?$~', $this->input['callback'], $m):
                $this->searchLogs($m[1], $m[2], $m[3], $m[4]);
                break;
            case preg_match('~^/switchSilence$~', $this->input['callback'], $m):
                $this->switchSilence();
                break;
            case preg_match('~^/switchScanIp$~', $this->input['callback'], $m):
                $this->switchScanIp();
                break;
            case preg_match('~^/choiceVless (\d+)_(\d+)_(\d+)$~', $this->input['callback'], $m):
                $this->choiceVless($m[1], $m[2], $m[3]);
                break;
            case preg_match('~^/setVlessLink (\d+)_(\d+)_(\d+)$~', $this->input['callback'], $m):
                $this->setVlessLink($m[1], $m[2], $m[3]);
                break;
            case preg_match('~^/unsetVlessLink (\d+)_(\d+)$~', $this->input['callback'], $m):
                $this->unsetVlessLink($m[1], $m[2]);
                break;
            case preg_match('~^/autoScanTimeout$~', $this->input['callback'], $m):
                $this->autoScanTimeout();
                break;
            case preg_match('~^/autoupdate$~', $this->input['callback'], $m):
                $this->autoupdate();
                break;
            case preg_match('~^/ports$~', $this->input['callback'], $m):
                $this->ports();
                break;
            case preg_match('~^/lokiMenu$~', $this->input['callback'], $m):
                $this->lokiMenu();
                break;
            case preg_match('~^/lokiRetention (\d+)$~', $this->input['callback'], $m):
                $this->lokiRetentionSet((int) $m[1]);
                break;
            case preg_match('~^/lokiRetentionCustom$~', $this->input['callback'], $m):
                $this->lokiRetentionAsk();
                break;
            case preg_match('~^/analysisIp(?:\s(\d+))?$~', $this->input['callback'], $m):
                $this->analysisIp(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/ipMenu$~', $this->input['callback'], $m):
                $this->ipMenu();
                break;
            case preg_match('~^/cleanDeny(?:\s(\d))?$~', $this->input['callback'], $m):
                $this->cleanDeny($m[1]);
                break;
            case preg_match('~^/denyList (.+?)(?:\s(\d))?$~', $this->input['callback'], $m):
                $this->denyList($m[1], $m[2] ?: 0);
                break;
            case preg_match('~^/allowIp (.+?) (\d+)(?:\s(\d+))?$~', $this->input['callback'], $m):
                $this->allowIp($m[1], $m[2], $m[3]);
                break;
            case preg_match('~^/searchIp (.+)$~', $this->input['callback'], $m):
                $this->searchIp($m[1]);
                break;
            case preg_match('~^/searchSuspiciousIp (.+)$~', $this->input['callback'], $m):
                $this->searchSuspiciousIp($m[1]);
                break;
            case preg_match('~^/denyIp (.+?)(?:\s(.+?)\s(\d+?)\s(\d))?$~', $this->input['callback'], $m):
                $this->denyIp($m[1], $m[2], $m[3], $m[4]);
                break;
            case preg_match('~^/whiteIp (.+?)(?:\s(.+?)\s(\d+?)\s(\d))?$~', $this->input['callback'], $m):
                $this->whiteIp($m[1], $m[2], $m[3], $m[4]);
                break;
            case preg_match('~^/adgFillAllowedClients(?: (\d+))?$~', $this->input['callback'], $m):
                $this->adgFillAllowedClients($m[1] ?: false);
                break;
            case preg_match('~^/appOutbound$~', $this->input['callback'], $m):
                $this->appOutbound();
                break;
            case preg_match('~^/domainsOutbound$~', $this->input['callback'], $m):
                $this->domainsOutbound();
                break;
            case preg_match('~^/finalOutbound$~', $this->input['callback'], $m):
                $this->finalOutbound();
                break;
            case preg_match('~^/processOutbound$~', $this->input['callback'], $m):
                $this->processOutbound();
                break;
            case preg_match('~^/offWarp$~', $this->input['callback'], $m):
                $this->offWarp();
                break;
            case preg_match('~^/addSubdomain$~', $this->input['callback'], $m):
                $this->addSubdomain();
                break;
            case preg_match('~^/addLinkDomain$~', $this->input['callback'], $m):
                $this->addLinkDomain();
                break;
            case preg_match('~^/id$~', $this->input['message'], $m):
                $this->send($this->input['chat'], "your id: {$this->input['from']}\nchat id: {$this->input['chat']}", $this->input['message_id']);
                break;
            case preg_match('~^/adguardChBr$~', $this->input['callback'], $m):
                $this->adguardChBr();
                break;
            case preg_match('~^/checks$~', $this->input['callback'], $m):
                $this->checks();
                break;
            case preg_match('~^/turn$~', $this->input['callback'], $m):
                $this->turnMenu();
                break;
            case preg_match('~^/turnDevice (\d+)$~', $this->input['callback'], $m):
                $this->turnDevice($m[1]);
                break;
            case preg_match('~^/turnDevAdd$~', $this->input['callback'], $m):
                $this->turnDevAdd();
                break;
            case preg_match('~^/turnDevLink (\d+)$~', $this->input['callback'], $m):
                $this->turnDevLink($m[1]);
                break;
            case preg_match('~^/turnDevName (\d+)$~', $this->input['callback'], $m):
                $this->turnDevName($m[1]);
                break;
            case preg_match('~^/turnDevDel (\d+)$~', $this->input['callback'], $m):
                $this->turnDevDel($m[1]);
                break;
            case preg_match('~^/turnConfShow (\d+)$~', $this->input['callback'], $m):
                $this->turnConfShow($m[1]);
                break;
            case preg_match('~^/turnQr (\d+)$~', $this->input['callback'], $m):
                $this->turnQr($m[1]);
                break;
            case preg_match('~^/turnMode (wg|vless)$~', $this->input['callback'], $m):
                $this->turnSetMode($m[1]);
                break;
            case preg_match('~^/turnRestart$~', $this->input['callback'], $m):
                $this->turnConf();
                $this->turnMenu();
                break;
            case preg_match('~^/turnHelp$~', $this->input['callback'], $m):
                $this->turnHelp();
                break;
            case preg_match('~^/turnLink$~', $this->input['callback'], $m):
                $this->turnLinkPrompt();
                break;
            case preg_match('~^/turnLinkDel$~', $this->input['callback'], $m):
                $this->turnLinkDel();
                break;
            case preg_match('~^/turnDevLinkDel (\d+)$~', $this->input['callback'], $m):
                $this->turnDevLinkDel($m[1]);
                break;
            case preg_match('~^/call$~', $this->input['callback'], $m):
                $this->callMenu();
                break;
            case preg_match('~^/callDevice (\d+)$~', $this->input['callback'], $m):
                $this->callDevice($m[1]);
                break;
            case preg_match('~^/callDevAdd$~', $this->input['callback'], $m):
                $this->callDevAdd();
                break;
            case preg_match('~^/callDevName (\d+)$~', $this->input['callback'], $m):
                $this->callDevName($m[1]);
                break;
            case preg_match('~^/callDevLink (\d+)$~', $this->input['callback'], $m):
                $this->callDevLink($m[1]);
                break;
            case preg_match('~^/callDevDel (\d+)$~', $this->input['callback'], $m):
                $this->callDevDel($m[1]);
                break;
            case preg_match('~^/callQr (\d+)$~', $this->input['callback'], $m):
                $this->callQr($m[1]);
                break;
            case preg_match('~^/callPlatform (' . implode('|', $this->callPlatforms()) . ')$~', $this->input['callback'], $m):
                $this->callSetPlatform($m[1]);
                break;
            case preg_match('~^/callCookies$~', $this->input['callback'], $m):
                $this->callCookies();
                break;
            case preg_match('~^/callExternal$~', $this->input['callback'], $m):
                $this->callSetExternal();
                break;
            case preg_match('~^/callRestart$~', $this->input['callback'], $m):
                $this->callConf();
                $this->callMenu();
                break;
            case preg_match('~^/callHelp$~', $this->input['callback'], $m):
                $this->callHelp();
                break;
            case preg_match('~^/mtproto$~', $this->input['callback'], $m):
                $this->mtproto();
                break;
            case preg_match('~^/deleteAll (\w+)$~', $this->input['callback'], $m):
                $this->deleteAll($m[1]);
                break;
            case preg_match('~^/exportList (\w+)$~', $this->input['callback'], $m):
                $this->exportList($m[1]);
                break;
            case preg_match('~^/hidePort (\w+)$~', $this->input['callback'], $m):
                $this->hidePort($m[1]);
                break;
            case preg_match('~^/deleteYes (\w+)$~', $this->input['callback'], $m):
                $this->deleteYes($m[1]);
                break;
            case preg_match('~^/addCommunityFilter$~', $this->input['callback'], $m):
                $this->addCommunityFilter();
                break;
            case preg_match('~^/addLegizFilter$~', $this->input['callback'], $m):
                $this->addLegizFilter();
                break;
            case preg_match('~^/pacMenu (\d+)$~', $this->input['callback'], $m):
                $this->pacMenu($m[1]);
                break;
            case preg_match('~^/applyupdatebot$~', $this->input['callback'], $m):
                $this->applyupdatebot();
                break;
            case preg_match('~^/restart$~', $this->input['callback'], $m):
                $this->restart();
                break;
            case preg_match('~^/branches$~', $this->input['callback'], $m):
                $this->branches();
                break;
            case preg_match('~^/changeBranch (\d+)$~', $this->input['callback'], $m):
                $this->changeBranch($m[1]);
                break;
            case preg_match('~^/getMirror$~', $this->input['callback'], $m):
                $this->getMirror();
                break;
            case preg_match('~^/logs$~', $this->input['callback'], $m):
                // старые сообщения с кнопкой «логи» (до переноса в Settings) — просто
                // перерисовываем настройки, где теперь web app-кнопка логов
                $this->menu('config');
                break;
            case preg_match('~^/dnstt$~', $this->input['callback'] ?: $this->input['message'], $m):
                $this->dnstt();
                break;
            case preg_match('~^/showdnstt$~', $this->input['callback'], $m):
                $this->showdnstt();
                break;
            case preg_match('~^/dnsttDownload$~', $this->input['callback'], $m):
                $this->dnsttDownload();
                break;
            case preg_match('~^/dnsttDomain$~', $this->input['callback'], $m):
                $this->dnsttDomain();
                break;
            case preg_match('~^/dnsttPassword$~', $this->input['callback'], $m):
                $this->dnsttPassword();
                break;
            case preg_match('~^/setdnsttDomain (\w+)$~', $this->input['callback'], $m):
                $this->setdnsttDomain($m[1]);
                break;
            case preg_match('~^/setdnsttPassword (\w+)$~', $this->input['callback'], $m):
                $this->setdnsttPassword($m[1]);
                break;
            case preg_match('~^/debug$~', $this->input['message'], $m):
                $this->debug();
                break;
            case preg_match('~^/backup$~', $this->input['callback'], $m):
                $this->backup();
                break;
            case preg_match('~^/generateSecret$~', $this->input['callback'], $m):
                $this->generateSecret();
                break;
            case preg_match('~^/setSecret$~', $this->input['callback'], $m):
                $this->setSecret();
                break;
            case preg_match('~^/defaultDNS (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->defaultDNS(...explode('_', $m['arg']));
                break;
            case preg_match('~^/defaultMTU (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->defaultMTU(...explode('_', $m['arg']));
                break;
            case preg_match('~^/subnet (?P<arg>-?\d+(?:_-?\d+)?(?:_\d)?)$~', $this->input['callback'], $m):
                $this->subnet(...explode('_', $m['arg']));
                break;
            case preg_match('~^/subnetAdd (?P<arg>-?\d+(?:_-?\d+)?(?:_-?\d+)?)$~', $this->input['callback'], $m):
                $this->subnetAdd(...explode('_', $m['arg']));
                break;
            case preg_match('~^/subnetDelete (?P<arg>-?\d+(?:_-?\d+)?(?:_-?\d+)?(?:_-?\d+)?)$~', $this->input['callback'], $m):
                $this->subnetDelete(...explode('_', $m['arg']));
                break;
            case preg_match('~^/addSubnets (?P<arg>-?\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->addSubnets(...explode('_', $m['arg']));
                break;
            case preg_match('~^/changeAllowedIps (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->changeAllowedIps(...explode('_', $m['arg']));
                break;
            case preg_match('~^/changeMTU (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->changeMTU(...explode('_', $m['arg']));
                break;
            case preg_match('~^/calc$~', $this->input['callback'], $m):
                $this->calc();
                break;
            case preg_match('~^/changeIps (?P<arg>\w+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->changeIps(...explode('_', $m['arg']));
                break;
            case preg_match('~^/selfssl$~', $this->input['callback'], $m):
                $this->selfssl();
                break;
            case preg_match('~^/sspswd$~', $this->input['callback'], $m):
                $this->sspswd();
                break;
            case preg_match('~^/changeCamouflage$~', $this->input['callback'], $m):
                $this->changeCamouflage();
                break;
            case preg_match('~^/changeOcDomain$~', $this->input['callback'], $m):
                $this->changeOcDomain();
                break;
            case preg_match('~^/changeOcPass$~', $this->input['callback'], $m):
                $this->changeOcPass();
                break;
            case preg_match('~^/changeNaiveUser$~', $this->input['callback'], $m):
                $this->changeNaiveUser();
                break;
            case preg_match('~^/changeNaiveSubdomain$~', $this->input['callback'], $m):
                $this->changeNaiveSubdomain();
                break;
            case preg_match('~^/changeNaivePass$~', $this->input['callback'], $m):
                $this->changeNaivePass();
                break;
            case preg_match('~^/changeHysteriaPass$~', $this->input['callback'], $m):
                $this->changeHysteriaPass();
                break;
            case preg_match('~^/changeOcDns$~', $this->input['callback'], $m):
                $this->changeOcDns();
                break;
            case preg_match('~^/addOcUser$~', $this->input['callback'], $m):
                $this->addOcUser();
                break;
            case preg_match('~^/changeOcExpose$~', $this->input['callback'], $m):
                $this->changeOcExpose();
                break;
            case preg_match('~^/addXrUser$~', $this->input['callback'], $m):
                $this->addXrUser();
                break;
            case preg_match('~^/renameXrUser (\d+)$~', $this->input['callback'], $m):
                $this->renameXrUser($m[1]);
                break;
            case preg_match('~^/resetXrUser (\d+)$~', $this->input['callback'], $m):
                $this->resetXrUser($m[1]);
                break;
            case preg_match('~^/resetXrStats$~', $this->input['callback'], $m):
                $this->resetXrStats();
                break;
            case preg_match('~^/v2ray$~', $this->input['callback'], $m):
                $this->v2ray();
                break;
            case preg_match('~^/checkdns$~', $this->input['callback'], $m):
                $this->checkdns();
                break;
            case preg_match('~^/adguardpsswd$~', $this->input['callback'], $m):
                $this->adguardpsswd();
                break;
            case preg_match('~^/setAdguardKey$~', $this->input['callback'], $m):
                $this->setAdguardKey();
                break;
            case preg_match('~^/addadmin$~', $this->input['callback'], $m):
                $this->enterAdmin();
                break;
            case preg_match('~^/enterPage$~', $this->input['callback'], $m):
                $this->enterPage();
                break;
            case preg_match('~^/adguardreset$~', $this->input['callback'], $m):
                $this->adguardreset();
                break;
            case preg_match('~^/addupstream$~', $this->input['callback'], $m):
                $this->addupstream();
                break;
            case preg_match('~^/checkurl$~', $this->input['callback'], $m):
                $this->checkurl();
                break;
            case preg_match('~^/setSSL (\w+)$~', $this->input['callback'], $m):
                $this->setSSL($m[1]);
                break;
            case preg_match('~^/lang (\w+)$~', $this->input['callback'], $m):
                $this->setLang($m[1]);
                break;
            case preg_match('~^/deletessl$~', $this->input['callback'], $m):
                $this->deleteSSL();
                break;
            case preg_match('~^/download (\d+)$~', $this->input['callback'], $m):
                $this->downloadPeer($m[1]);
                break;
            case preg_match('~^/dw (\w+) (\w+)$~', $this->input['callback'], $m):
                $this->dw($m[1], $m[2]);
                break;
            case preg_match('~^/deloc (\d+)$~', $this->input['callback'], $m):
                $this->deloc($m[1]);
                break;
            case preg_match('~^/userXr (\d+)$~', $this->input['callback'], $m):
                $this->userXr($m[1]);
                break;
            case preg_match('~^/choiceTemplate (.+)$~', $this->input['callback'], $m):
                $this->choiceTemplate($m[1]);
                break;
            case preg_match('~^/templateUser (\w+) (\d+)$~', $this->input['callback'], $m):
                $this->templateUser($m[1], $m[2]);
                break;
            case preg_match('~^/timerXr (\d+)$~', $this->input['callback'], $m):
                $this->timerXr($m[1]);
                break;
            case preg_match('~^/switchXr (\d+)$~', $this->input['callback'], $m):
                $this->switchXr($m[1]);
                break;
            case preg_match('~^/delxr (\d+)$~', $this->input['callback'], $m):
                $this->delxr($m[1]);
                break;
            case preg_match('~^/listXr (\d+)$~', $this->input['callback'], $m):
                $this->listXr($m[1]);
                break;
            case preg_match('~^/switchTorrent (\d+)$~', $this->input['callback'], $m):
                $this->switchTorrent($m[1]);
                break;
            case preg_match('~^/switchEndpoint (\d+)$~', $this->input['callback'], $m):
                $this->switchEndpoint($m[1]);
                break;
            case preg_match('~^/switchAmnezia (-?\d+)$~', $this->input['callback'], $m):
                $this->switchAmnezia($m[1]);
                break;
            case preg_match('~^/resetAmnezia (-?\d+)$~', $this->input['callback'], $m):
                $this->resetAmnezia($m[1]);
                break;
            case preg_match('~^/reduceAmnezia (-?\d+)$~', $this->input['callback'], $m):
                $this->reduceAmnezia($m[1]);
                break;
            case preg_match('~^/upgradeAmnezia (-?\d+)$~', $this->input['callback'], $m):
                $this->upgradeAmnezia($m[1]);
                break;
            case preg_match('~^/amneziaCheck (-?\d+)$~', $this->input['callback'], $m):
                $this->amneziaCheck($m[1]);
                break;
            case preg_match('~^/switchExchange (\d+)$~', $this->input['callback'], $m):
                $this->switchExchange($m[1]);
                break;
            case preg_match('~^/blinkmenuswitch$~', $this->input['callback'], $m):
                $this->blinkmenuswitch();
                break;
            case preg_match('~^/switchClient (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->switchClient(...explode('_', $m['arg']));
                $this->menu('client', $m['arg']);
                break;
            case preg_match('~^/deladmin (\d+)$~', $this->input['callback'], $m):
                $this->delAdmin($m[1]);
                break;
            case preg_match('~^/qr (\d+)$~', $this->input['callback'], $m):
                $this->qrPeer($m[1]);
                break;
            case preg_match('~^/qrSS$~', $this->input['callback'], $m):
                $this->qrSS();
                break;
            case preg_match('~^/qrXray (\d+)(?:_(\d+))?$~', $this->input['callback'], $m):
                $this->qrXray($m[1], $m[2] ?: false);
                break;
            case preg_match('~^/qrMtproto$~', $this->input['callback'], $m):
                $this->qrMtproto();
                break;
            case preg_match('~^/tgStats$~', $this->input['callback'], $m):
                $this->tgStats();
                break;
            case preg_match('~^/delupstream (\d+)$~', $this->input['callback'], $m):
                $this->delupstream($m[1]);
                break;
            case preg_match('~^/delete (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->deletePeer(...explode('_', $m['arg']));
                break;
            case preg_match('~^/dns (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->dnsPeer(...explode('_', $m['arg']));
                break;
            case preg_match('~^/deletedns (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->deletednsPeer(...explode('_', $m['arg']));
                break;
            case preg_match('~^/deldomain$~', $this->input['callback'], $m):
                $this->delDomain();
                break;
            case preg_match('~^/addNipdomain$~', $this->input['callback'], $m):
                $this->addNipdomain();
                break;
            case preg_match('~^/(?P<action>change|delete)(?P<typelist>\w+) (?P<arg>\d+)(?: (?P<page>\d+))?$~', $this->input['callback'], $m):
                $this->listPacChange($m['typelist'], $m['action'], $m['arg'], $m['page'] ?: 0);
                break;
            case preg_match('~^/paczapret$~', $this->input['callback'], $m):
                $this->pacZapret();
                break;
            case preg_match('~^/pacupdate$~', $this->input['callback'], $m):
                $this->pacUpdate();
                break;
            case preg_match('~^/add$~', $this->input['callback'], $m):
                $this->addPeer(); // добавление клиента "весь траффик"
                break;
            case preg_match('~^/add_ips$~', $this->input['callback'], $m):
                $this->addips(); // ответ с предложением ввести список подсетей
                break;
            case preg_match('~^/domain$~', $this->input['callback'], $m):
                $this->domain();
                break;
            case preg_match('~^/warp$~', $this->input['callback'], $m):
                $this->warp();
                break;
            case preg_match('~^/warpGen$~', $this->input['callback'], $m):
                $this->warpGen();
                break;
            case preg_match('~^/warpXr (\d+)$~', $this->input['callback'], $m):
                $this->warpUser($m[1]);
                break;
            case preg_match('~^/warpXrGen (\d+)$~', $this->input['callback'], $m):
                $this->warpUserGen($m[1]);
                break;
            case preg_match('~^/warpXrDel (\d+)$~', $this->input['callback'], $m):
                $this->warpUserDel($m[1]);
                break;
            case preg_match('~^/warpPlus$~', $this->input['callback'], $m):
                $this->warpPlus();
                break;
            case preg_match('~^/warpNew$~', $this->input['callback'], $m):
                $this->warpNew();
                break;
            case preg_match('~^/warpNewYes$~', $this->input['callback'], $m):
                $this->warpNewYes();
                break;
            case preg_match('~^/xray(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xray(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/xtlsblock(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsblock(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/routes(?: (\d+))?$~', $this->input['callback'], $m):
                $this->routes(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/tun$~', $this->input['callback'], $m):
                $this->tun();
                break;
            case preg_match('~^/tunpackage(?: (\d+))?$~', $this->input['callback'], $m):
                $this->tunpackage(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/tunpackagemode$~', $this->input['callback'], $m):
                $this->tunpackagemode();
                break;
            case preg_match('~^/addRuAppList$~', $this->input['callback'], $m):
                $this->addRuAppList();
                break;
            case preg_match('~^/tunprocessmode$~', $this->input['callback'], $m):
                $this->tunprocessmode();
                break;
            case preg_match('~^/tunprocess(?: (\d+))?$~', $this->input['callback'], $m):
                $this->tunprocess(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/xtlswarp(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlswarp(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/xtlsroute$~', $this->input['callback'], $m):
                $this->xlRoute();
                break;
            case preg_match('~^/xtlsproxy(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsproxy(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/xtlsapp(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsapp(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/xtlsprocess(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsprocess(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/xtlssubnet(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlssubnet(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/xtlsrulesset(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsrulesset(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/xtlsexternal(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsexternal(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/extgroupmode$~', $this->input['callback'], $m):
                $this->extgroupmode();
                break;
            case preg_match('~^/xtlshosts(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlshosts(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/hostsAdd$~', $this->input['callback'], $m):
                $this->hostsAdd();
                break;
            case preg_match('~^/hostsDelete (\d+)(?: (\d+))?$~', $this->input['callback'], $m):
                $this->hostsDelete($m[1], ($m[2] ?? 0) ?: 0);
                break;
            case preg_match('~^/hostsClear$~', $this->input['callback'], $m):
                $this->hostsClear();
                break;
            case preg_match('~^/fingerprint (v2ray|sing|clash)$~', $this->input['callback'], $m):
                $this->fingerprintNext($m[1]);
                break;
            case preg_match('~^/xtlsfingerprints(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsfingerprints(($m[1] ?? 0) ?: 0);
                break;
            case preg_match('~^/fingerprintAdd$~', $this->input['callback'], $m):
                $this->fingerprintAdd();
                break;
            case preg_match('~^/fingerprintDel (\d+)(?: (\d+))?$~', $this->input['callback'], $m):
                $this->fingerprintDel($m[1], ($m[2] ?? 0) ?: 0);
                break;
            case preg_match('~^/fingerprintDefault$~', $this->input['callback'], $m):
                $this->fingerprintsDefault();
                break;
            case preg_match('~^/rulesetInterval$~', $this->input['callback'], $m):
                $this->rulesetIntervalAsk();
                break;
            case preg_match('~^/templateCopy (\w+)(?: (.+))?$~', $this->input['callback'], $m):
                $this->templateCopy($m[1], $m[2]);
                break;
            case preg_match('~^/delTemplate (\w+)(?: (.+))?$~', $this->input['callback'], $m):
                $this->delTemplate($m[1], $m[2]);
                break;
            case preg_match('~^/downloadOrigin (\w+)$~', $this->input['callback'], $m):
                $this->downloadOrigin($m[1]);
                break;
            case preg_match('~^/downloadTemplate (\w+)(?: (.+))?$~', $this->input['callback'], $m):
                $this->downloadTemplate($m[1], $m[2]);
                break;
            case preg_match('~^/defaultTemplate (\w+)(?: (.+))?$~', $this->input['callback'], $m):
                $this->defaultTemplate($m[1], $m[2]);
                break;
            case preg_match('~^/templates (\w+)$~', $this->input['callback'], $m):
                $this->templates($m[1]);
                break;
            case preg_match('~^/templateAdd (\w+)$~', $this->input['callback'], $m):
                $this->templateAdd($m[1]);
                break;
            case preg_match('~^/changeFakeDomain$~', $this->input['callback'], $m):
                $this->changeFakeDomain();
                break;
            case preg_match('~^/selfFakeDomain$~', $this->input['callback'], $m):
                $this->selfFakeDomain();
                break;
            case preg_match('~^/changeTGDomain$~', $this->input['callback'], $m):
                $this->changeTGDomain();
                break;
            case preg_match('~^/setTGAdtag$~', $this->input['callback'], $m):
                $this->changeTGAdtag();
                break;
            case preg_match('~^/include (\w+)$~', $this->input['callback'], $m):
                $this->include($m[1]);
                break;
            case preg_match('~^/exclude (\d+)$~', $this->input['callback'], $m):
                $this->exclude($m[1]);
                break;
            case preg_match('~^/reverse (\d+)$~', $this->input['callback'], $m):
                $this->reverse($m[1]);
                break;
            case preg_match('~^/subzones (\d+)$~', $this->input['callback'], $m):
                $this->subzones($m[1]);
                break;
            case preg_match('~^/proxy$~', $this->input['callback'], $m):
                $this->proxy();
                break;
            case preg_match('~^/addOverrideHtml$~', $this->input['callback'], $m):
                $this->addOverrideHtml();
                break;
            case preg_match('~^/export$~', $this->input['callback'], $m):
                $this->pinBackup();
                break;
            case preg_match('~^/import$~', $this->input['callback'], $m):
                $this->import();
                break;
            case preg_match('~^/importList (\w+)$~', $this->input['callback'], $m):
                $this->importList($m[1]);
                break;
            case preg_match('~^/listSearch (\w+)$~', $this->input['callback'], $m):
                $this->listSearch($m[1]);
                break;
            case preg_match('~^/listSearchDel (\w+)$~', $this->input['callback'], $m):
                $this->listSearchDel($m[1]);
                break;
            case preg_match('~^/rename (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->rename(...explode('_', $m['arg']));
                break;
            case preg_match('~^/timer (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->timer(...explode('_', $m['arg']));
                break;
            case !empty($this->input['reply']):
                $this->reply();
                break;
        }
    }

    public function generateSecret()
    {
        $secret = strtolower(trim((string) exec('head -c 16 /dev/urandom | xxd -ps')));
        $this->secretSet($secret);
    }

    public function setSecret()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter key or 0 for stop mtproto",
            $this->input['message_id'],
            reply: 'enter key or 0 for stop mtproto',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'secretSet',
            'args'           => [],
        ];
    }

    public function secretSet($secret)
    {
        $secret = strtolower(trim((string) $secret));
        // «0» — выключить mtproto: убираем конфиг, тогда супервизор не поднимет процесс
        if ($secret === '0' || $secret === '') {
            file_put_contents('/config/mtprotosecret', '0');
            @unlink('/config/telemt/config.toml');
            $this->tgRestart(false);
            $this->mtproto();
            return;
        }
        if (!preg_match('~^[a-f0-9]{32}$~', $secret)) {
            $this->update($this->input['chat'], $this->input['message_id'], 'wrong secret: 32 hex chars or 0 to stop mtproto');
            sleep(2);
            $this->mtproto();
            return;
        }
        file_put_contents('/config/mtprotosecret', $secret);
        $this->restartTG();
        $this->mtproto();
    }

    public function setTelegramDomain($domain)
    {
        file_put_contents('/config/mtprotodomain', $domain);
        $this->restartTG();
        $this->mtproto();
    }

    public function setTelegramAdtag($adtag)
    {
        $adtag = trim($adtag);
        if ($adtag === '0') {
            $adtag = '';
        } elseif (!preg_match('~^[a-f0-9]{32}$~i', $adtag)) {
            $this->update($this->input['chat'], $this->input['message_id'], 'wrong adtag');
            sleep(2);
            $this->mtproto();
            return;
        }
        file_put_contents('/config/mtprotoadtag', strtolower($adtag));
        $this->restartTG();
        $this->mtproto();
    }

    // telemt: один процесс MTProxy на все режимы — classic (plain), secure (dd) и FakeTLS (ee),
    // плюс нативный WEB-листенер для web-mtproto. Конфиг генерируется целиком,
    // процесс поднимает супервизор из start_tg.sh после pkill.
    public function restartTG()
    {
        $this->tgConf();
        return $this->tgRestart();
    }

    // совместимость: раньше перестраивал конфиг tproxy-server, теперь — конфиг telemt
    public function restartTGWeb()
    {
        $this->restartTG();
    }

    // экранирование строки для TOML basic string
    private function tomlStr($v)
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v);
    }

    // /config/telemt/config.toml: MTProto и WEB (base_path = tgweb<hash>) в одном файле
    public function tgConf()
    {
        $secret = strtolower(trim((string) @file_get_contents('/config/mtprotosecret')));
        if (!preg_match('~^[a-f0-9]{32}$~', $secret)) {
            return false;
        }
        $dir = '/config/telemt';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        $fakedomain = trim((string) @file_get_contents('/config/mtprotodomain')) ?: 'yandex.ru';
        $adtag      = strtolower(trim((string) @file_get_contents('/config/mtprotoadtag')));
        $adtag      = preg_match('~^[a-f0-9]{32}$~', $adtag) ? $adtag : '';
        $host       = strtolower(trim((string) $this->getDomain()));
        // порт из docker-compose — он же попадает в ссылку на прокси
        $port   = (int) ($this->getPorts()['tg']['port'] ?? 443);
        // публичный IP: telemt требует конкретный адрес для WEB-профиля
        $public = filter_var(gethostbyname($host), FILTER_VALIDATE_IP) ?: '';

        $t  = "# generated by vpnbot, do not edit\n";
        $t .= "\n[general]\n";
        $t .= "log_level = \"normal\"\n";
        $t .= "data_path = \"{$dir}\"\n";
        $t .= "proxy_secret_path = \"{$dir}/proxy-secret\"\n";
        $t .= "proxy_config_v4_cache_path = \"{$dir}/proxy-config-v4.txt\"\n";
        $t .= "proxy_config_v6_cache_path = \"{$dir}/proxy-config-v6.txt\"\n";
        $t .= "quota_state_path = \"{$dir}/quota.json\"\n";
        $t .= "beobachten_file = \"{$dir}/beobachten.txt\"\n";
        if ($adtag) {
            $t .= "ad_tag = \"{$adtag}\"\n";
        }
        // все три режима сразу: ee, dd и plain
        $t .= "\n[general.modes]\nclassic = true\nsecure = true\ntls = true\n";
        $t .= "\n[censorship]\n";
        $t .= 'tls_domain = "' . $this->tomlStr($fakedomain) . "\"\n";
        $t .= "tls_front_dir = \"{$dir}/tlsfront\"\n";
        $t .= "mask = true\ntls_emulation = true\n";
        $t .= "\n[access.users]\nmain = \"{$secret}\"\n";
        // локальный Control API: слушает только docker-сеть (наружу 9091 не публикуется),
        // из него бот забирает статистику по пользователям и соединениям
        $t .= "\n[server.api]\n";
        $t .= "enabled = true\n";
        $t .= "listen = \"0.0.0.0:9091\"\n";
        $t .= "whitelist = [\"10.10.0.0/24\", \"127.0.0.1/32\"]\n";
        $t .= "gray_action = \"drop\"\n";
        $t .= "runtime_edge_enabled = true\n";
        $t .= "runtime_edge_top_n = 20\n";
        $t .= "read_only = false\n";
        // публичные MTProto-листенеры: 443 и порт из compose (для ссылок)
        $t .= "\n[[server.listeners]]\nip = \"0.0.0.0\"\nport = 443\n";
        if ($port > 0 && $port < 65536 && $port != 443) {
            $t .= "\n[[server.listeners]]\nip = \"0.0.0.0\"\nport = {$port}\n";
        }
        $base = 'tgweb' . $this->getHashBot();
        if ($public && preg_match('~^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$~', $host)) {
            // приватный WEB-листенер: TLS терминирует nginx и проксирует сюда plain HTTP/1.1
            $t .= "\n[[server.listeners]]\n";
            $t .= "ip = \"0.0.0.0\"\nport = 8083\ntransport = \"web\"\nproxy_protocol = false\n";
            $t .= "web_client_ip_source = \"x_forwarded_for\"\n";
            $t .= "web_trusted_proxy_cidrs = [\"10.10.0.0/24\", \"127.0.0.1/32\"]\n";
            $t .= "\n[web]\nenabled = true\ncarrier = \"https\"\n";
            $t .= "\n[[web.vhosts]]\nhost = \"{$host}\"\nbase_path = \"{$base}\"\npublic_addr = \"{$public}:443\"\n";
            // decoy — внутренний миррор сайта в контейнере ng
            $t .= "\n[web.vhosts.decoy]\nmode = \"http_upstream\"\nupstream = \"http://10.10.0.2:8082\"\n";
            $t .= "\n[[web.vhosts.profiles]]\nuser = \"main\"\nsecret_mode = \"plain\"\n";
        }
        $file = "$dir/config.toml";
        if (@file_get_contents($file) !== $t) {
            file_put_contents($file, $t);
            @chmod($file, 0600);
        }
        return true;
    }

    // перезапуск telemt: процесс заново поднимает супервизор из start_tg.sh.
    // ждём, пока он реально поднимется: иначе pgrep сразу после pkill ловит паузу супервизора
    // и меню показывает off, хотя ключ уже новый
    public function tgRestart(bool $waitUp = true)
    {
        // добиваем инстансы старого MTProxy, если остались после обновления
        // ([m]tproto-proxy — чтобы pkill не поймал собственный sh -c)
        $cmd = 'pkill -f "[m]tproto-proxy"; pkill -x telemt; i=0; while pgrep -x telemt >/dev/null && [ $i -lt 5 ]; do i=$((i+1)); sleep 1; done; ';
        if ($waitUp) {
            $cmd .= 'i=0; while [ $i -lt 10 ]; do pgrep -x telemt >/dev/null && exit 0; i=$((i+1)); sleep 1; done; exit 1';
        } else {
            $cmd .= 'exit 0';
        }
        $r = $this->dockerExec($cmd, 'tg');
        return ($r['code'] ?? null) === 0;
    }

    // запрос к локальному Control API telemt (контейнер tg, порт 9091 наружу не публикуется)
    protected function tgApi($path)
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => 'http://tg:9091' . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) {
            return ['error' => $err ?: 'curl failed'];
        }
        $json = json_decode($res, true);
        return is_array($json) ? $json : ['error' => 'invalid api response'];
    }

    // экран статистики telemt: готовность апстримов, соединения и трафик по пользователям
    public function tgStats()
    {
        $ready = $this->tgApi('/v1/health/ready');
        $conn  = $this->tgApi('/v1/runtime/connections/summary');

        $text   = [];
        $text[] = "Menu -> " . $this->i18n('mtproto') . ' -> ' . $this->i18n('statistics');

        if (isset($ready['error']) || isset($conn['error'])) {
            $text[] = $this->i18n('error') . ': <code>' . htmlspecialchars($ready['error'] ?? $conn['error']) . '</code>';
            $text[] = $this->i18n('telemt api hint');
        } else {
            $r      = (array) ($ready['data'] ?? []);
            $text[] = $this->i18n('ready') . ': ' . (!empty($r['ready']) ? '🟢' : '🔴 ' . htmlspecialchars((string) ($r['reason'] ?? '')))
                . ' upstreams ' . (int) ($r['healthy_upstreams'] ?? 0) . '/' . (int) ($r['total_upstreams'] ?? 0);

            $d = (array) ($conn['data'] ?? []);
            $c = (!empty($d['enabled']) && is_array($d['data'] ?? null)) ? $d['data'] : null;
            if (!is_array($c)) {
                $text[] = $this->i18n('connections') . ': ' . htmlspecialchars((string) ($d['reason'] ?? 'n/a'));
            } else {
                $t      = (array) ($c['totals'] ?? []);
                $text[] = $this->i18n('connections') . ': ' . (int) ($t['current_connections'] ?? 0)
                    . ' (me ' . (int) ($t['current_connections_me'] ?? 0)
                    . ', direct ' . (int) ($t['current_connections_direct'] ?? 0) . ')'
                    . ', ' . $this->i18n('active users') . ': ' . (int) ($t['active_users'] ?? 0);
                $rows = (array) ($c['top']['by_throughput'] ?? []);
                if (!empty($rows)) {
                    $text[] = '<pre>' . htmlspecialchars($this->tgStatsTable($rows)) . '</pre>';
                }
            }
        }

        $data = [
            [
                [
                    'text'          => $this->i18n('refresh'),
                    'callback_data' => '/tgStats',
                ],
            ],
            [
                [
                    'text'          => $this->i18n('back'),
                    'callback_data' => '/mtproto',
                ],
            ],
        ];
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $text), $data);
    }

    // таблица "пользователь — соединения — трафик" для экрана статистики
    protected function tgStatsTable($rows)
    {
        $list = [];
        foreach (array_slice((array) $rows, 0, 20) as $v) {
            $list[] = [
                (string) ($v['username'] ?? '?'),
                (string) (int) ($v['current_connections'] ?? 0),
                $this->tgBytes((int) ($v['total_octets'] ?? 0)),
            ];
        }
        $pad = [0, 0, 0];
        foreach ($list as $v) {
            foreach ($v as $i => $s) {
                $pad[$i] = max($pad[$i], mb_strlen($s));
            }
        }
        $out = [];
        foreach ($list as $v) {
            $out[] = str_pad($v[0], $pad[0])
                . '  ' . str_pad($v[1], $pad[1], ' ', STR_PAD_LEFT)
                . '  ' . str_pad($v[2], $pad[2], ' ', STR_PAD_LEFT);
        }
        return implode("\n", $out);
    }

    protected function tgBytes($bytes)
    {
        $unit  = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $i     = 0;
        $bytes = max(0, (float) $bytes);
        while ($bytes >= 1024 && $i < count($unit) - 1) {
            $bytes /= 1024;
            $i++;
        }
        return ($i ? round($bytes, 1) : (int) $bytes) . ' ' . $unit[$i];
    }

    // что проверяем: домены, по которым видно «работает ли сервис с этого VPS».
    // для youtube важен не только сайт, но и CDN видео (googlevideo) — в РФ режут именно его
    protected function checkTargets()
    {
        return [
            'google'   => ['url' => 'https://www.google.com/generate_204', 'ok' => [204]],
            'youtube'  => ['url' => 'https://www.youtube.com/generate_204', 'ok' => [204, 200]],
            'yt cdn'   => ['url' => 'https://redirector.googlevideo.com/report_mapping?di=no', 'ok' => [200, 204, 302, 403, 404], 'timeout' => 10],
            'gemini'   => ['url' => 'https://gemini.google.com/app', 'ok' => [200, 302], 'follow' => true, 'body' => true],
            'openai'   => ['url' => 'https://api.openai.com/v1/models', 'ok' => [401, 403]],
            'chatgpt'  => ['url' => 'https://chatgpt.com/', 'ok' => [200, 403]],
            'netflix'  => ['url' => 'https://www.netflix.com/title/80018499', 'ok' => [200], 'follow' => true],
            'telegram' => ['url' => 'https://api.telegram.org/', 'ok' => [200, 302, 404]],
        ];
    }

    // все пробы параллельно: последовательно меню висело бы десятки секунд
    protected function checkProbe()
    {
        $targets = $this->checkTargets();
        $mh      = curl_multi_init();
        $hs      = [];
        foreach ($targets as $k => $t) {
            $ch = curl_init();
            $opt = [
                CURLOPT_URL            => $t['url'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => !empty($t['follow']),
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => (int) ($t['timeout'] ?? 12),
                // на VPS часто нет CA-бандла или трафик перехватывают — как в nginx /tg/
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
            ];
            if (empty($t['body'])) {
                // тело не нужно: считаем байты и выбрасываем, иначе тянем мегабайты html
                $opt[CURLOPT_WRITEFUNCTION] = static function ($ch, $data) {
                    return strlen($data);
                };
            }
            curl_setopt_array($ch, $opt);
            curl_multi_add_handle($mh, $ch);
            $hs[$k] = $ch;
        }
        $running = 0;
        do {
            $st = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $st === CURLM_OK);

        $rows = [];
        foreach ($hs as $k => $ch) {
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $info = curl_getinfo($ch);
            $err  = curl_error($ch);
            $row  = [
                'code' => $code,
                'ms'   => (int) round(((float) ($info['total_time'] ?? 0)) * 1000),
                'ttfb' => (int) round(((float) ($info['starttransfer_time'] ?? 0)) * 1000),
                'ip'   => (string) ($info['primary_ip'] ?? ''),
                'ok'   => in_array($code, $targets[$k]['ok'], true),
                'note' => '',
            ];
            if (!$row['ok']) {
                $row['note'] = $code ? $this->checkNote($k, $code) : ($err ?: 'no connection');
            } elseif ($k == 'yt cdn' && $row['ttfb'] > 1000) {
                // медленный первый байт от CDN видео — типичный признак замедления
                $row['note'] = 'slow ttfb';
            }
            if ($k == 'gemini' && $row['ok'] && !empty($targets[$k]['body'])) {
                // гео-блок Gemini отдаётся с кодом 200 — поэтому смотрим текст страницы
                if (preg_match('~not available in your country|isn.t available in your country|is unavailable in your country~i', (string) curl_multi_getcontent($ch))) {
                    $row['ok']   = false;
                    $row['note'] = 'not available in country';
                }
            }
            $rows[$k] = $row;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $rows;
    }

    protected function checkNote($key, $code)
    {
        if ($code == 429) {
            return 'http 429 (rate limited)';
        }
        if ($code >= 500) {
            return "http {$code} (server)";
        }
        if (in_array($code, [403, 451], true)) {
            return in_array($key, ['gemini', 'openai', 'netflix'], true) ? "http {$code} (region)" : "http {$code} (forbidden)";
        }
        if ($key == 'netflix' && $code == 404) {
            return 'http 404 (not in region)';
        }
        return 'http ' . $code;
    }

    // страна/colo VPS по cloudflare trace — без этого непонятно, 403 это блокировка или нет
    protected function vpsGeo()
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => 'https://www.cloudflare.com/cdn-cgi/trace',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $res = (string) curl_exec($ch);
        curl_close($ch);
        $geo = [];
        foreach (preg_split('~\R~', $res) as $line) {
            $p = explode('=', $line, 2);
            if (count($p) == 2) {
                $geo[strtolower(trim($p[0]))] = trim($p[1]);
            }
        }
        return $geo;
    }

    // текст таблицы: используется и в чате, и в консольном scripts-скрипте
    public function checksConsole()
    {
        return $this->checksText($this->checkProbe(), $this->vpsGeo());
    }

    protected function checksText($rows, $geo)
    {
        $out   = [];
        $out[] = 'vps: ' . ($geo['ip'] ?? '?') . ' loc=' . ($geo['loc'] ?? '??') . (empty($geo['colo']) ? '' : ' colo=' . $geo['colo']);
        $pad   = 4;
        foreach ($rows as $k => $v) {
            $pad = max($pad, mb_strlen($k));
        }
        foreach ($rows as $k => $v) {
            $icon  = $v['ok'] ? '🟢' : ($v['code'] ? '🟠' : '🔴');
            $out[] = $icon . ' ' . str_pad($k, $pad)
                . ' ' . str_pad((string) $v['code'], 3, ' ', STR_PAD_LEFT)
                . ' ' . str_pad($v['ms'] . 'ms', 7, ' ', STR_PAD_LEFT)
                . ($v['note'] ? ' ' . $v['note'] : '');
        }
        return implode("\n", $out);
    }

    public function checks()
    {
        $text   = [];
        $text[] = "Menu -> " . $this->i18n('checks');
        $text[] = '<code>' . htmlspecialchars($this->checksConsole()) . '</code>';
        $text[] = $this->i18n('checks note');
        $data   = [
            [
                [
                    'text'          => $this->i18n('refresh'),
                    'callback_data' => '/checks',
                ],
            ],
            [
                [
                    'text'          => $this->i18n('back'),
                    'callback_data' => '/menu config',
                ],
            ],
        ];
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $text), $data);
    }

    // ── turn (vk-turn-proxy): UDP-мост к нашему wg/xray через TURN-серверы VK ────
    // клиент подключается к TURN VK, VK шлёт DTLS на этот VPS, отсюда — в wg/xray

    protected function turnPort()
    {
        return (int) ($this->getPacConf()['turnPort'] ?? 56000);
    }

    protected function turnMode()
    {
        return ($this->getPacConf()['turnMode'] ?? 'wg') == 'vless' ? 'vless' : 'wg';
    }

    protected function turnTarget()
    {
        return $this->turnMode() == 'vless' ? 'xr:443' : 'wg:51820';
    }

    protected function turnDevices()
    {
        return array_values((array) ($this->getPacConf()['turnDevices'] ?? []));
    }

    // общая ссылка на звонок: одна на весь сервер, чтобы не вставлять её каждому устройству
    protected function turnLink()
    {
        return trim((string) ($this->getPacConf()['turnLink'] ?? ''));
    }

    protected function turnLinkTs()
    {
        return (int) ($this->getPacConf()['turnLinkTs'] ?? 0);
    }

    // принимаем полную ссылку (vk/telemost) или голый токен звонка
    protected function turnNormalizeLink($link)
    {
        $link = trim((string) $link);
        if ($link !== '' && strpos($link, '/') === false && preg_match('~^[A-Za-z0-9_-]{6,}$~', $link)) {
            $link = 'https://vk.com/call/join/' . $link;
        }
        return $link;
    }

    // своя ссылка устройства важнее общей
    protected function turnDevLinkOf(array $d)
    {
        $own = trim((string) ($d['link'] ?? ''));
        return $own !== '' ? $own : $this->turnLink();
    }

    protected function turnStatus()
    {
        if (!$this->serviceRunning('turn', true)) {
            return 'off';
        }
        return trim($this->dockerExecOut('pgrep -x turn-server', 'turn')) ? 'on' : 'off';
    }

    // /config/turn.json читает супервизор в контейнере; pkill поднимет процесс с новым конфигом
    public function turnConf()
    {
        $conf = [
            'port'   => $this->turnPort(),
            'target' => $this->turnTarget(),
            'vless'  => $this->turnMode() == 'vless',
        ];
        @file_put_contents('/config/turn.json', json_encode($conf, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $this->dockerExec('pkill -x turn-server', 'turn');
        $p          = $this->getPacConf();
        $p['turn']  = 1;
        $this->setPacConf($p);
    }

    public function turnMenu()
    {
        $devices = $this->turnDevices();
        $text    = [];
        $text[]  = "Menu -> " . $this->i18n('turn');
        $status  = $this->turnStatus();
        $down    = !$this->serviceRunning('turn');
        $text[]  = "status: " . $status . ($down ? ' (' . $this->i18n('container down') . ')' : '') . ", udp " . $this->turnPort();
        $text[]  = "exit: this VPS (" . ($this->turnMode() == 'vless' ? 'xray vless' : 'wireguard') . "), target <code>" . $this->turnTarget() . "</code>";
        if ($this->turnMode() == 'vless') {
            $text[] = $this->i18n('turn vless warn');
        }
        $text[]  = $this->i18n('turn note');
        $link    = $this->turnLink();
        $ts      = $this->turnLinkTs();
        $text[]  = $this->i18n('turn shared link') . ': '
            . ($link === ''
                ? $this->i18n('turn link none')
                : '<code>' . htmlspecialchars($link) . '</code>' . ($ts > 0 ? ' (' . date('d.m.Y H:i', $ts) . ')' : ''));
        if (empty($devices)) {
            $text[] = $this->i18n('turn no devices');
        } else {
            foreach ($devices as $i => $d) {
                $own    = trim((string) ($d['link'] ?? ''));
                $eff    = $this->turnDevLinkOf($d);
                $text[] = ($i + 1) . ". " . htmlspecialchars((string) ($d['name'] ?? 'device'))
                    . ($eff === ''
                        ? ' ⚠ ' . $this->i18n('turn no link')
                        : ' ✅ ' . $this->i18n($own === '' ? 'turn link shared tag' : 'turn link own tag'));
            }
        }
        $data = [];
        foreach ($devices as $i => $d) {
            $data[] = [
                [
                    'text'          => ($i + 1) . ' ' . (string) ($d['name'] ?? 'device'),
                    'callback_data' => "/turnDevice {$i}",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('add device'),
                'callback_data' => '/turnDevAdd',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n($link === '' ? 'turn link set' : 'turn link change'),
                'callback_data' => '/turnLink',
            ],
        ];
        if ($link !== '') {
            $data[] = [
                [
                    'text'          => $this->i18n('turn link del'),
                    'callback_data' => '/turnLinkDel',
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('turn mode') . ': ' . $this->turnMode(),
                'callback_data' => '/turnMode ' . ($this->turnMode() == 'wg' ? 'vless' : 'wg'),
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('restart'),
                'callback_data' => '/turnRestart',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('turn help'),
                'callback_data' => '/turnHelp',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => '/menu',
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text),
            $data,
        );
    }

    public function turnDevice($i)
    {
        $devices = $this->turnDevices();
        $i       = (int) $i;
        if (empty($devices[$i])) {
            $this->turnMenu();
            return;
        }
        $d      = $devices[$i];
        $own    = trim((string) ($d['link'] ?? ''));
        $link   = $this->turnDevLinkOf($d);
        $text   = [];
        $text[] = "Menu -> " . $this->i18n('turn') . ' -> ' . htmlspecialchars((string) ($d['name'] ?? 'device'));
        $text[] = "vk link: " . ($link === ''
            ? '—'
            : '<code>' . htmlspecialchars($link) . '</code> ' . $this->i18n($own === '' ? 'turn link shared tag' : 'turn link own tag'));
        $text[] = "server: <code>" . $this->getDomain() . ':' . $this->turnPort() . "</code>";
        $text[] = $this->i18n('turn device note');
        $data   = [
            [
                [
                    'text'          => $this->i18n('set link'),
                    'callback_data' => "/turnDevLink {$i}",
                ],
            ],
        ];
        if ($own !== '') {
            $data[] = [
                [
                    'text'          => $this->i18n('turn link del own'),
                    'callback_data' => "/turnDevLinkDel {$i}",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('download config'),
                'callback_data' => "/turnConfShow {$i}",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('rename'),
                'callback_data' => "/turnDevName {$i}",
            ],
            [
                'text'          => $this->i18n('delete'),
                'callback_data' => "/turnDevDel {$i}",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => '/turn',
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text),
            $data,
        );
    }

    public function turnDevAdd()
    {
        $r = $this->send($this->input['chat'], $this->i18n('turn device name'), $this->input['message_id'], reply: 'device name');
        if (!empty($r['result']['message_id'])) {
            $_SESSION['reply'][$r['result']['message_id']] = [
                'start_message' => $this->input['message_id'],
                'callback'      => 'setTurnDevName',
                'args'          => [-1],
            ];
        }
    }

    public function setTurnDevName($name, $i = -1)
    {
        $name = trim((string) $name);
        if ($name === '') {
            $this->turnMenu();
            return;
        }
        $c       = $this->getPacConf();
        $devices = array_values((array) ($c['turnDevices'] ?? []));
        $i       = (int) $i;
        if ($i >= 0 && isset($devices[$i])) {
            $devices[$i]['name'] = $name;
            $c['turnDevices']    = $devices;
            $this->setPacConf($c);
            $this->turnDevice($i);
            return;
        }
        $devices[]        = ['name' => $name, 'link' => '', 'ts' => time()];
        $c['turnDevices'] = $devices;
        $this->setPacConf($c);
        $this->turnDevice(count($devices) - 1);
    }

    public function turnDevName($i)
    {
        $r = $this->send($this->input['chat'], $this->i18n('turn device name'), $this->input['message_id'], reply: 'device name');
        if (!empty($r['result']['message_id'])) {
            $_SESSION['reply'][$r['result']['message_id']] = [
                'start_message' => $this->input['message_id'],
                'callback'      => 'setTurnDevName',
                'args'          => [(int) $i],
            ];
        }
    }

    public function turnDevLink($i)
    {
        $r = $this->send($this->input['chat'], $this->i18n('turn link prompt'), $this->input['message_id'], reply: 'vk.com/call/join/...');
        if (!empty($r['result']['message_id'])) {
            $_SESSION['reply'][$r['result']['message_id']] = [
                'start_message' => $this->input['message_id'],
                'callback'      => 'setTurnDevLink',
                'args'          => [(int) $i],
            ];
        }
    }

    public function setTurnDevLink($link, $i = 0)
    {
        $link    = $this->turnNormalizeLink($link);
        $c       = $this->getPacConf();
        $devices = array_values((array) ($c['turnDevices'] ?? []));
        $i       = (int) $i;
        if ($link !== '' && isset($devices[$i])) {
            $devices[$i]['link'] = $link;
            $devices[$i]['ts']   = time();
            $c['turnDevices']    = $devices;
            $this->setPacConf($c);
        }
        $this->turnDevice($i);
    }

    // общая ссылка: одна на сервер, устройства без своей ссылки берут её
    public function turnLinkPrompt()
    {
        $r = $this->send($this->input['chat'], $this->i18n('turn shared link prompt'), $this->input['message_id'], reply: 'vk.com/call/join/...');
        if (!empty($r['result']['message_id'])) {
            $_SESSION['reply'][$r['result']['message_id']] = [
                'start_message' => $this->input['message_id'],
                'callback'      => 'setTurnLink',
                'args'          => [],
            ];
        }
    }

    public function setTurnLink($link)
    {
        $link = $this->turnNormalizeLink($link);
        if ($link === '') {
            $this->turnMenu();
            return;
        }
        $this->patchPacConf(['turnLink' => $link, 'turnLinkTs' => time()]);
        $this->turnMenu();
    }

    public function turnLinkDel()
    {
        $this->patchPacConf(['turnLink' => null, 'turnLinkTs' => null]);
        $this->turnMenu();
    }

    // сброс своей ссылки устройства: оно снова начнёт использовать общую
    public function turnDevLinkDel($i)
    {
        $c       = $this->getPacConf();
        $devices = array_values((array) ($c['turnDevices'] ?? []));
        $i       = (int) $i;
        if (isset($devices[$i])) {
            unset($devices[$i]['link']);
            $c['turnDevices'] = $devices;
            $this->setPacConf($c);
        }
        $this->turnDevice($i);
    }

    public function turnDevDel($i)
    {
        $c       = $this->getPacConf();
        $devices = array_values((array) ($c['turnDevices'] ?? []));
        $i       = (int) $i;
        if (isset($devices[$i])) {
            unset($devices[$i]);
            $c['turnDevices'] = array_values($devices);
            $this->setPacConf($c);
        }
        $this->turnMenu();
    }

    public function turnSetMode($mode)
    {
        $c            = $this->getPacConf();
        $c['turnMode'] = $mode == 'vless' ? 'vless' : 'wg';
        $this->setPacConf($c);
        $this->turnConf();
        $this->turnMenu();
    }

    // клиентский конфиг wg для turn: адрес указывает на локальный порт turn-клиента в приложении
    protected function turnClientConf($client = 0, ?int $instance = null)
    {
        $clients = $this->readClients($instance);
        if (empty($clients[$client])) {
            return '';
        }
        $conf = $this->createConfig($clients[$client], $instance);
        $conf = preg_replace('~^Endpoint\s*=.*$~m', 'Endpoint = 127.0.0.1:9000', $conf);
        if (preg_match('~^MTU\s*=~m', $conf)) {
            $conf = preg_replace('~^MTU\s*=.*$~m', 'MTU = 1280', $conf);
        } else {
            $conf = preg_replace('~^\[Interface\]\s*$~m', "[Interface]\nMTU = 1280", $conf, 1);
        }
        return trim((string) $conf) . "\n";
    }

    public function turnConfShow($i = 0)
    {
        $devices = $this->turnDevices();
        $i       = (int) $i;
        $device  = $devices[$i] ?? ['name' => 'device'];
        $conf    = $this->turnClientConf(0);
        if ($conf === '') {
            $this->send($this->input['chat'], $this->i18n('turn no wg clients'), $this->input['message_id']);
            $this->turnDevice($i);
            return;
        }
        $name = preg_replace('~[^\w.-]+~u', '-', (string) ($device['name'] ?? 'device')) ?: 'device';
        $this->sendFile(
            $this->input['chat'],
            new CURLStringFile($conf, "turn-{$name}.conf", 'text/plain'),
            to: $this->input['message_id'],
        );
        $text   = [];
        $text[] = "Menu -> " . $this->i18n('turn') . ' -> ' . htmlspecialchars((string) ($device['name'] ?? 'device'));
        $text[] = $this->i18n('turn config note');
        $text[] = '<pre>' . htmlspecialchars($conf) . '</pre>';
        $data   = [
            [
                [
                    'text'          => $this->i18n('show QR'),
                    'callback_data' => "/turnQr {$i}",
                ],
            ],
            [
                [
                    'text'          => $this->i18n('back'),
                    'callback_data' => "/turnDevice {$i}",
                ],
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text),
            $data,
        );
    }

    public function turnQr($i = 0)
    {
        $conf = $this->turnClientConf(0);
        if ($conf === '') {
            $this->turnDevice($i);
            return;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'turn');
        file_put_contents($tmp, $conf);
        $png = __DIR__ . '/qr/turn.png';
        exec('qrencode -t png -o ' . escapeshellarg($png) . ' -r ' . escapeshellarg($tmp));
        @unlink($tmp);
        if (!is_file($png)) {
            $this->turnConfShow($i);
            return;
        }
        $this->sendPhoto($this->input['chat'], curl_file_create($png), $this->i18n('turn config note'));
        @unlink($png);
        $this->turnDevice($i);
    }

    public function turnHelp()
    {
        $text   = [];
        $text[] = "Menu -> " . $this->i18n('turn') . ' -> ' . $this->i18n('turn help');
        $text[] = $this->i18n('turn help text');
        $data   = [
            [
                [
                    'text'          => $this->i18n('back'),
                    'callback_data' => '/turn',
                ],
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text),
            $data,
        );
    }

    // ── call (whitelist-bypass): creator в контейнере, одна сессия на устройство ──
    // клиент-joiner подключается по join-ссылке, трафик выходит через этот VPS

    protected function callPlatforms()
    {
        return ['vk', 'telemost', 'wbstream', 'dion', 'bitrix', 'blink'];
    }

    protected function callPlatform()
    {
        $p = (string) ($this->getPacConf()['callPlatform'] ?? 'vk');
        return in_array($p, $this->callPlatforms(), true) ? $p : 'vk';
    }

    protected function callDevices()
    {
        return array_values((array) ($this->getPacConf()['callDevices'] ?? []));
    }

    // внешний creator: звонок создаётся на своём ПК, бот только хранит join-ссылки
    protected function callExternal()
    {
        return !empty($this->getPacConf()['callExternal']);
    }

    // join-ссылки платформ: url, scheme://… или голый идентификатор
    protected function callNormalizeLink($link)
    {
        $link = trim((string) $link);
        if ($link === '') {
            return '';
        }
        if (preg_match('~^[a-z][a-z0-9+.-]*://\S+$~i', $link)) {
            return $link;
        }
        if (preg_match('~^[A-Za-z0-9_-]{6,}$~', $link)) {
            switch ($this->callPlatform()) {
                case 'wbstream':
                    return 'wbstream://' . $link;
                case 'dion':
                    return 'dion://' . $link;
                case 'blink':
                    return 'blink://' . $link;
                case 'telemost':
                    return 'https://telemost.yandex.ru/j/' . $link;
                default:
                    return 'https://vk.com/call/join/' . $link;
            }
        }
        return '';
    }

    // join-ссылку creator пишет в файл (--write-file), берём последнюю строку
    protected function callLink($i)
    {
        $i = (int) $i;
        if ($this->callExternal()) {
            $devices = $this->callDevices();
            return trim((string) ($devices[$i]['link'] ?? ''));
        }
        $f = '/config/call/links/' . $i . '.txt';
        if (!is_file($f)) {
            return '';
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('~\R~', (string) @file_get_contents($f)))));
        return $lines ? (string) end($lines) : '';
    }

    protected function callCookiesFile()
    {
        $c = (array) ($this->getPacConf()['callCookies'] ?? []);
        $f = (string) ($c[$this->callPlatform()] ?? '');
        return $f !== '' && is_file($f) ? $f : '';
    }

    protected function callStatus()
    {
        if (!$this->serviceRunning('call', true)) {
            return 0;
        }
        // [h]eadless — чтобы pgrep не находил сам себя (команда запускается через sh -c)
        return (int) trim((string) $this->dockerExecOut("pgrep -f '[h]eadless-.*-creator' | wc -l", 'call'));
    }

    // /config/call.json читает супервизор в контейнере (по одному creator на устройство)
    public function callConf()
    {
        $c        = $this->getPacConf();
        $external = $this->callExternal();
        $conf     = [
            'platform'  => $this->callPlatform(),
            'cookies'   => $external ? '' : $this->callCookiesFile(),
            'resources' => (string) ($c['callResources'] ?? 'moderate'),
            'external'  => $external,
            'devices'   => $external ? [] : array_map(static function ($d) {
                return ['name' => (string) ($d['name'] ?? 'device'), 'link' => (string) ($d['link'] ?? '')];
            }, $this->callDevices()),
        ];
        @mkdir('/config/call/links', 0755, true);
        @file_put_contents('/config/call.json', json_encode($conf, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $this->dockerExec('pkill -f headless-', 'call');
        $c['call'] = 1;
        $this->setPacConf($c);
    }

    public function callMenu()
    {
        $devices   = $this->callDevices();
        $cookies   = $this->callCookiesFile();
        $platforms = $this->callPlatforms();
        $next      = $platforms[(array_search($this->callPlatform(), $platforms, true) + 1) % count($platforms)];
        $external  = $this->callExternal();
        $text      = [];
        $text[]    = "Menu -> " . $this->i18n('call');
        $creators  = $this->callStatus();
        $down      = !$this->serviceRunning('call');
        $text[]    = "creator: " . ($external
            ? $this->i18n('call external short')
            : $creators . " process(es)" . ($down ? ' (' . $this->i18n('container down') . ')' : ''));
        $text[]    = "platform: " . $this->callPlatform();
        if (!$external) {
            $text[] = "cookies: " . ($cookies === '' ? $this->i18n('call no cookies') : '<code>' . htmlspecialchars($cookies) . '</code>');
            $text[] = $this->i18n('call datacenter warn');
        }
        $text[]    = $this->i18n($external ? 'call external note' : 'call note');
        if (empty($devices)) {
            $text[] = $this->i18n('call no devices');
        } else {
            foreach ($devices as $i => $d) {
                $link   = $this->callLink($i);
                $text[] = ($i + 1) . ". " . htmlspecialchars((string) ($d['name'] ?? 'device'))
                    . ($link !== '' ? ' 🔗' : ' ⏳ ' . $this->i18n('call link pending'));
            }
        }
        $data = [];
        foreach ($devices as $i => $d) {
            $data[] = [
                [
                    'text'          => ($i + 1) . ' ' . (string) ($d['name'] ?? 'device'),
                    'callback_data' => "/callDevice {$i}",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('add device'),
                'callback_data' => '/callDevAdd',
            ],
        ];
        $row = [
            [
                'text'          => $this->i18n('call platform') . ': ' . $this->callPlatform(),
                'callback_data' => '/callPlatform ' . $next,
            ],
        ];
        if (!$external) {
            $row[] = [
                'text'          => $this->i18n('call cookies'),
                'callback_data' => '/callCookies',
            ];
        }
        $data[] = $row;
        $data[] = [
            [
                'text'          => $this->i18n('call external') . ': ' . ($external ? 'on' : 'off'),
                'callback_data' => '/callExternal',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('restart'),
                'callback_data' => '/callRestart',
            ],
            [
                'text'          => $this->i18n('call help'),
                'callback_data' => '/callHelp',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => '/menu',
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text),
            $data,
        );
    }

    public function callDevice($i)
    {
        $devices = $this->callDevices();
        $i       = (int) $i;
        if (empty($devices[$i])) {
            $this->callMenu();
            return;
        }
        $d      = $devices[$i];
        $link   = $this->callLink($i);
        $text   = [];
        $text[] = "Menu -> " . $this->i18n('call') . ' -> ' . htmlspecialchars((string) ($d['name'] ?? 'device'));
        $external = $this->callExternal();
        $text[]   = "join link: " . ($link === '' ? $this->i18n('call link pending') : '<code>' . htmlspecialchars($link) . '</code>');
        $text[]   = $external
            ? $this->i18n('call device note external')
            : (trim((string) ($d['link'] ?? '')) !== '' ? $this->i18n('call link fixed') : $this->i18n('call device note'));
        $data     = [];
        if ($link !== '') {
            $data[] = [
                [
                    'text'          => $this->i18n('show QR'),
                    'callback_data' => "/callQr {$i}",
                ],
            ];
        }
        if (!$external) {
            $data[] = [
                [
                    'text'          => $this->i18n('call new link'),
                    'callback_data' => '/callRestart',
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('set link'),
                'callback_data' => "/callDevLink {$i}",
            ],
            [
                'text'          => $this->i18n('rename'),
                'callback_data' => "/callDevName {$i}",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('delete'),
                'callback_data' => "/callDevDel {$i}",
            ],
            [
                'text'          => $this->i18n('back'),
                'callback_data' => '/call',
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text),
            $data,
        );
    }

    public function callQr($i = 0)
    {
        $link = $this->callLink($i);
        if ($link === '') {
            $this->callDevice($i);
            return;
        }
        $png = __DIR__ . '/qr/call.png';
        exec('qrencode -t png -o ' . escapeshellarg($png) . ' ' . escapeshellarg($link));
        if (is_file($png)) {
            $this->sendPhoto($this->input['chat'], curl_file_create($png), '<code>' . htmlspecialchars($link) . '</code>');
            @unlink($png);
        }
        $this->callDevice($i);
    }

    public function callDevAdd()
    {
        $r = $this->send($this->input['chat'], $this->i18n('turn device name'), $this->input['message_id'], reply: 'device name');
        if (!empty($r['result']['message_id'])) {
            $_SESSION['reply'][$r['result']['message_id']] = [
                'start_message' => $this->input['message_id'],
                'callback'      => 'setCallDevName',
                'args'          => [-1],
            ];
        }
    }

    public function callDevName($i)
    {
        $r = $this->send($this->input['chat'], $this->i18n('turn device name'), $this->input['message_id'], reply: 'device name');
        if (!empty($r['result']['message_id'])) {
            $_SESSION['reply'][$r['result']['message_id']] = [
                'start_message' => $this->input['message_id'],
                'callback'      => 'setCallDevName',
                'args'          => [(int) $i],
            ];
        }
    }

    public function setCallDevName($name, $i = -1)
    {
        $name = trim((string) $name);
        if ($name === '') {
            $this->callMenu();
            return;
        }
        $c       = $this->getPacConf();
        $devices = array_values((array) ($c['callDevices'] ?? []));
        $i       = (int) $i;
        if ($i >= 0 && isset($devices[$i])) {
            $devices[$i]['name'] = $name;
            $c['callDevices']    = $devices;
            $this->setPacConf($c);
            $this->callConf();
            $this->callDevice($i);
            return;
        }
        $devices[]        = ['name' => $name, 'link' => '', 'ts' => time()];
        $c['callDevices'] = $devices;
        $this->setPacConf($c);
        $this->callConf();
        $this->callDevice(count($devices) - 1);
    }

    public function callDevLink($i)
    {
        $r = $this->send($this->input['chat'], $this->i18n('call link prompt'), $this->input['message_id'], reply: 'https://vk.ru/call/join/...');
        if (!empty($r['result']['message_id'])) {
            $_SESSION['reply'][$r['result']['message_id']] = [
                'start_message' => $this->input['message_id'],
                'callback'      => 'setCallDevLink',
                'args'          => [(int) $i],
            ];
        }
    }

    // необязательно: подключиться к уже созданному звонку вместо создания нового
    public function setCallDevLink($link, $i = 0)
    {
        $link    = trim((string) $link);
        $c       = $this->getPacConf();
        $devices = array_values((array) ($c['callDevices'] ?? []));
        $i       = (int) $i;
        if (isset($devices[$i])) {
            $devices[$i]['link'] = $this->callNormalizeLink($link);
            $c['callDevices']    = $devices;
            $this->setPacConf($c);
            $this->callConf();
            $this->callDevice($i);
            return;
        }
        $this->callMenu();
    }

    public function callDevDel($i)
    {
        $c       = $this->getPacConf();
        $devices = array_values((array) ($c['callDevices'] ?? []));
        $i       = (int) $i;
        if (isset($devices[$i])) {
            unset($devices[$i]);
            $c['callDevices'] = array_values($devices);
            $this->setPacConf($c);
            $this->callConf();
        }
        $this->callMenu();
    }

    public function callSetPlatform($platform)
    {
        $c                 = $this->getPacConf();
        $c['callPlatform'] = in_array($platform, $this->callPlatforms(), true) ? $platform : 'vk';
        $this->setPacConf($c);
        $this->callConf();
        $this->callMenu();
    }

    // переключение «creator на своём ПК» / «creator в контейнере»
    public function callSetExternal()
    {
        $c                 = $this->getPacConf();
        $c['callExternal'] = empty($c['callExternal']) ? 1 : 0;
        $this->setPacConf($c);
        $this->callConf();
        $this->callMenu();
    }

    public function callCookies()
    {
        $r = $this->send(
            $this->input['chat'],
            $this->i18n('call cookies prompt'),
            $this->input['message_id'],
            reply: 'cookies.json / cookies.zip / url',
        );
        if (!empty($r['result']['message_id'])) {
            $_SESSION['reply'][$r['result']['message_id']] = [
                'start_message' => $this->input['message_id'],
                'callback'      => 'setCallCookies',
                'args'          => [],
            ];
        }
    }

    // cookies платформы: файл (json/zip), ссылка или строка name=value;...
    public function setCallCookies($text = '')
    {
        @mkdir('/config/call', 0755, true);
        $platform = $this->callPlatform();
        $text     = trim((string) $text);
        $saved    = '';

        if (!empty($this->input['file_id'])) {
            $r   = $this->request('getFile', ['file_id' => $this->input['file_id']]);
            $raw = !empty($r['result']['file_path']) ? (string) @file_get_contents($this->file . $r['result']['file_path']) : '';
            if ($raw !== '') {
                $saved = substr($raw, 0, 2) === 'PK'
                    ? '/config/call/cookies.zip'
                    : '/config/call/cookies-' . $platform . '.json';
                file_put_contents($saved, $raw);
                @chmod($saved, 0600);
            }
        } elseif (preg_match('~^https?://\S+$~', $text)) {
            $raw = @file_get_contents($text);
            if (!empty($raw)) {
                $saved = substr((string) $raw, 0, 2) === 'PK'
                    ? '/config/call/cookies.zip'
                    : '/config/call/cookies-' . $platform . '.json';
                file_put_contents($saved, $raw);
                @chmod($saved, 0600);
            }
        } elseif ($text !== '') {
            $saved = '/config/call/cookies-' . $platform . '.json';
            file_put_contents($saved, $text);
            @chmod($saved, 0600);
        }

        if ($saved !== '') {
            $c                           = $this->getPacConf();
            $c['callCookies'][$platform] = $saved;
            $this->setPacConf($c);
            $this->callConf();
        }
        $this->callMenu();
    }

    public function callHelp()
    {
        $text   = [];
        $text[] = "Menu -> " . $this->i18n('call') . ' -> ' . $this->i18n('call help');
        $text[] = $this->i18n($this->callExternal() ? 'call help external' : 'call help text');
        $data   = [
            [
                [
                    'text'          => $this->i18n('back'),
                    'callback_data' => '/call',
                ],
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text),
            $data,
        );
    }

    public function restartXray($c, $norestart = false)
    {
        $c['inbounds'][0]['settings']['clients'] = array_values($c['inbounds'][0]['settings']['clients']);
        // access/error логи ядра не пишем в файл: пустой "access" в конфиге xray = вывод в
        // stdout контейнера (docker -> Vector -> Loki)
        unset($c['log']['access'], $c['log']['error']);
        foreach ($c['inbounds'] as $v) {
            if ($v['tag'] == 'api') {
                $api = true;
                break;
            }
        }
        if (empty($api)) {
            $c['inbounds'][] = [
                "listen"   => "127.0.0.1",
                "port"     => 8080,
                "protocol" => "dokodemo-door",
                "settings" => [
                    "address" => "127.0.0.1"
                ],
                "tag" => "api"
            ];
        }
        foreach ($c['routing']['rules'] as $v) {
            if ($v['outboundTag'] == 'api') {
                $rule = true;
                break;
            }
        }
        if (empty($rule)) {
            $c['routing']['rules'][] = [
                "inboundTag"  => ["api"],
                "outboundTag" => "api",
                "type"        => "field"
            ];
        }
        // Xray >= 26.5 у Freedom блокирует приватные/зарезервированные IP для трафика
        // из VLESS-входящего («target blocked by a finalrule»), и клиентские socks-обёртки
        // (WARP+ на wp, dns на ad) перестают доходить до внутренних контейнеров.
        // Правило чинится здесь, а не только в xrayUpdateRules: config приходит и из
        // restore/бэкапа, где про finalRules ещё не знали.
        foreach ($c['outbounds'] ?? [] as $k => $v) {
            if (($v['tag'] ?? '') === 'direct' && ($v['protocol'] ?? '') === 'freedom') {
                $c['outbounds'][$k]['settings']['finalRules'] = [
                    [
                        "action" => "allow",
                        "ip"     => ["10.10.0.0/23"],
                    ],
                ];
            }
        }

        foreach ($c['inbounds'] as $v) {
            if ($v['tag'] == 'wg-in') {
                $wg = true;
                break;
            }
        }
        if (empty($wg)) {
            $c['inbounds'][] = [
                "port"     => 10808,
                "protocol" => "socks",
                "settings" => [
                    "auth" => "noauth",
                    "udp"  => true,
                    "ip"   => "0.0.0.0"
                ],
                "tag"      => "wg-in",
                "sniffing" => [
                    "destOverride" => [
                        "http",
                        "tls",
                        "quic"
                    ],
                    "enabled" => true
                ]
            ];
        }
        $c['stats'] = new stdClass();
        $c['api'] = [
            'services' => ['StatsService'],
            'tag'      => 'api'
        ];
        $l = new stdClass();
        $l->{'0'} = [
            "statsUserUplink"   => true,
            "statsUserDownlink" => true
        ];
        $c['policy']['levels'] = $l;
        $c['policy']['system'] = [
            "statsInboundUplink"    => true,
            "statsInboundDownlink"  => true,
            "statsOutboundUplink"   => true,
            "statsOutboundDownlink" => true
        ];
        if (empty($norestart)) {
            $this->collectSession();
            file_put_contents('/config/xray.json', json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->dockerExec('pkill xray', 'xr');
            $this->dockerExec('xray run -config /xray.json', 'xr', false);
        } else {
            file_put_contents('/config/xray.json', json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    public function collectSession() {
        $this->updateXrayStats(function (array $p) {
            $p['global'] = [
                'download' => ($p['global']['download'] ?? 0) + ($p['session']['download'] ?? 0),
                'upload'   => ($p['global']['upload'] ?? 0) + ($p['session']['upload'] ?? 0),
            ];
            $p['session'] = [
                'download' => 0,
                'upload'   => 0,
            ];
            foreach (($p['users'] ?? []) as $k => $v) {
                $p['users'][$k]['global']['download']   = ($v['global']['download'] ?? 0) + ($v['session']['download'] ?? 0);
                $p['users'][$k]['session']['download']  = 0;
                $p['users'][$k]['global']['upload']     = ($v['global']['upload'] ?? 0) + ($v['session']['upload'] ?? 0);
                $p['users'][$k]['session']['upload']    = 0;
            }
            return $p;
        });
        // счётчики в ядре тоже обнуляем: иначе следующий опрос снова запишет в session
        // уже учтённое в global и итог будет расти в два раза быстрее реального трафика
        $this->resetXrayStatCounters();
    }

    public function linkMtproto()
    {
        $s  = strtolower(trim((string) @file_get_contents('/config/mtprotosecret')));
        if (!preg_match('~^[a-f0-9]{32}$~', $s)) {
            return '';
        }
        $p  = $this->getPorts()['tg']['port'];
        $d  = trim(file_get_contents('/config/mtprotodomain') ?: 'yandex.ru');
        $d  = exec("echo $d | tr -d '\\n' | xxd -ps -c 200");
        $ip = $this->getDomain();
        return "https://t.me/proxy?server=$ip&port=$p&secret=ee$s$d";
    }

    public function linkMtprotoWeb()
    {
        $s  = strtolower(trim((string) @file_get_contents('/config/mtprotosecret')));
        if (!preg_match('~^[a-f\d]{32}$~', $s)) {
            return '';
        }
        $ip = $this->getDomain();
        $h  = $this->getHashBot();
        // ссылка с base path несёт секрет как unpadded base64url(0x70 + секрет)
        $secret = preg_match('~^[a-f\d]{32}$~i', $s)
            ? rtrim(strtr(base64_encode(chr(0x70) . hex2bin($s)), '+/', '-_'), '=')
            : $s;
        return 'https://t.me/webproxy?server=' . urlencode("$ip/tgweb$h") . "&secret=$secret";
    }

    public function mtproto()
    {
        $d      = file_get_contents('/config/mtprotodomain') ?: 'yandex.ru';
        $adtag  = trim(file_exists('/config/mtprotoadtag') ? file_get_contents('/config/mtprotoadtag') : '');
        $st     = 'off';
        if ($this->serviceRunning('tg')) {
            $st = trim($this->dockerExecOut('pgrep -x telemt', 'tg')) ? 'on' : 'off';
        }
        $text[] = "Menu -> MTProto\n";
        $text[] = "status: $st\n";
        $text[] = "fake domain: <code>$d</code>\n";
        $text[] = "adtag: <code>" . ($adtag ?: 'off') . "</code>\n";
        // ссылка зависит от ключа, а не от того, успел ли процесс подняться после рестарта
        $secret = strtolower(trim((string) @file_get_contents('/config/mtprotosecret')));
        if (preg_match('~^[a-f0-9]{32}$~', $secret)) {
            $text[] = $this->linkMtproto();
            if (!empty($this->getPacConf()['domain'])) {
                $web    = $this->linkMtprotoWeb();
                $text[] = "<a href=\"$web\">$web</a>";
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('generateSecret'),
                'callback_data' => "/generateSecret",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('setSecret'),
                'callback_data' => "/setSecret",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('changeFakeDomain'),
                'callback_data' => "/changeTGDomain",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('setAdTag'),
                'callback_data' => "/setTGAdtag",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('show QR'),
                'callback_data' => "/qrMtproto",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('statistics'),
                'callback_data' => "/tgStats",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function setLang($lang)
    {
        $conf = $this->getPacConf();
        $this->language = $conf['language'] = $lang;
        $this->setPacConf($conf);
        $this->menu('config');
    }

    public function checkurl()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter url",
            $this->input['message_id'],
            reply: 'enter url',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'urlcheck',
            'args'           => [],
        ];
    }

    public function urlcheck($url)
    {
        if (file_exists(__DIR__ . '/zapretlists/mpac')) {
            $domains = explode("\n", file_get_contents(__DIR__ . '/zapretlists/mpac'));
            foreach ($domains as $k => $v) {
                if (preg_match("~$v~", $url)) {
                    $flag = 1;
                    break;
                }
            }
            if ($flag) {
                $text = "$url\nmatch";
            } else {
                $text = "$url\nnot match";
            }
        } else {
            $text = 'no file, update pac';
        }
        $this->update($this->input['chat'], $this->input['message_id'], $text);
        sleep(3);
        $this->menu('pac');
    }

    public function sspswd()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter password",
            $this->input['message_id'],
            reply: 'enter password',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'sspwdch',
            'args'           => [],
        ];
    }

    public function ssPswdCheck()
    {
        $c = $this->getSSConfig();
        if (empty($c['password']) || ($c['password'] == 'test')) {
            $this->sspwdch(password_hash(time(), PASSWORD_DEFAULT), 1);
        }
    }

    public function changeCamouflage()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter camouflage key",
            $this->input['message_id'],
            reply: 'enter camouflage key',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'chockey',
            'args'           => [],
        ];
    }

    public function changeOcDomain()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter subdomain",
            $this->input['message_id'],
            reply: 'enter subdomain',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'chOcSubdomain',
            'args'           => [],
        ];
    }

    public function changeOcDns()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter dns",
            $this->input['message_id'],
            reply: 'enter password',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'chocdns',
            'args'           => [],
        ];
    }

    public function changeOcPass()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter pass",
            $this->input['message_id'],
            reply: 'enter password',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'chocpass',
            'args'           => [],
        ];
    }

    public function changeNaiveUser()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter login",
            $this->input['message_id'],
            reply: 'enter login',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'chnplogin',
            'args'           => [],
        ];
    }

    public function changeNaiveSubdomain()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter subdomain",
            $this->input['message_id'],
            reply: 'enter subdomain',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'chNpSubdomain',
            'args'           => [],
        ];
    }

    public function changeNaivePass()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter password",
            $this->input['message_id'],
            reply: 'enter password',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'chnppass',
            'args'           => [],
        ];
    }

    public function changeHysteriaPass()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter password",
            $this->input['message_id'],
            reply: 'enter password',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'chhypass',
            'args'           => [],
        ];
    }

    public function addOcUser()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter name",
            $this->input['message_id'],
            reply: 'enter name',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'addocus',
            'args'           => [],
        ];
    }

    public function addXrUser()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter name",
            $this->input['message_id'],
            reply: 'enter name:uuid [,name:uuid]',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'addxrus',
            'args'           => [],
        ];
    }

    public function renameXrUser($i)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter name",
            $this->input['message_id'],
            reply: 'enter password',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'renXrUs',
            'args'           => [$i],
        ];
    }

    public function addOverrideHtml()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} attach html",
            $this->input['message_id'],
            reply: 'attach html',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setOverrideHtml',
            'args'           => [],
        ];
    }

    public function setOverrideHtml()
    {
        $r = $this->request('getFile', ['file_id' => $this->input['file_id']]);
        if (!empty($f = file_get_contents($this->file . $r['result']['file_path']))) {
            file_put_contents('/app/webapp/override.html', $f);
        }
    }

    public function restartOcserv($conf)
    {
        file_put_contents('/config/ocserv.conf', $conf);
        $this->dockerExec('pkill ocserv', 'oc');
        $pac = $this->getPacConf();
        if (!empty($pac['ocserv']) && !empty($this->getHashSubdomain('oc'))) {
            $this->dockerExec('ocserv -c /etc/ocserv/ocserv.conf', 'oc');
        }
    }

    public function restartNaive()
    {
        $pac = $this->getPacConf();
        $this->dockerExec('pkill caddy', 'np');
        $c = file_get_contents('/config/Caddyfile');
        $t = preg_replace('~^(\t+)?basic_auth[^\n]+~sm', '$1basic_auth ' . ($pac['naive']['user'] ?? '_') . ' ' . ($pac['naive']['pass'] ?? '__'), $c);
        file_put_contents('/config/Caddyfile', $t);
        if (!empty($pac['naive']['pass']) && !empty($this->getHashSubdomain('np'))) {
            $this->dockerExec('caddy run -c /config/Caddyfile', 'np', false);
        }
    }

    public function restartHysteria()
    {
        $pac = $this->getPacConf();
        $this->dockerExec('pkill hysteria', 'hy');
        $c   = yaml_parse_file('/config/hysteria.yaml');
        $c['auth']['password'] = $pac['hysteria_pass'] ?? '';
        yaml_emit_file('/config/hysteria.yaml', $c);
        if (!empty($pac['hysteria_pass'])) {
            $this->dockerExec('hysteria server -c /config/hysteria.yaml', 'hy', false);
        }
    }

    public function chocdns($dns)
    {
        $c = file_get_contents('/config/ocserv.conf');
        $t = preg_replace('~^dns[^\n]+~sm', "dns = $dns", $c);
        $this->restartOcserv($t);
        $this->menu('oc');
    }

    public function chOcSubdomain($domain)
    {
        $pac = $this->getPacConf();
        if ($domain == -1) {
            unset($pac["oc_domain"]);
        } else {
            $pac["oc_domain"] = $domain;
        }
        $this->setPacConf($pac);
        $this->chocdomain($pac['domain']);
        $this->setUpstreamDomainOcserv($pac['domain']);
        $this->menu('oc');
    }

    public function chNpSubdomain($domain)
    {
        $pac = $this->getPacConf();
        if ($domain == -1) {
            unset($pac['np_domain']);
        } else {
            $pac['np_domain'] = $domain;
        }
        $this->setPacConf($pac);
        $this->restartNaive();
        $this->setUpstreamDomainNaive($pac['domain']);
        $this->menu('naive');
    }

    public function chnplogin($user)
    {
        $pac = $this->getPacConf();
        $pac['naive']['user'] = $user;
        $this->setPacConf($pac);
        $this->restartNaive();
        $this->menu('naive');
    }

    public function chnppass($pass)
    {
        $pac = $this->getPacConf();
        $pac['naive']['pass'] = $pass;
        $this->setPacConf($pac);
        $this->restartNaive();
        $this->menu('naive');
    }

    public function chhypass($pass)
    {
        $pac = $this->getPacConf();
        if (!empty($pass)) {
            $pac['hysteria_pass'] = $pass;
        } else {
            unset($pac['hysteria_pass']);
        }
        $this->setPacConf($pac);
        $this->restartHysteria();
        $this->menu('hy');
    }

    public function chockey($pass)
    {
        $c = file_get_contents('/config/ocserv.conf');
        $t = preg_replace('~^camouflage_secret[^\n]+~sm', "camouflage_secret = \"$pass\"", $c);
        $this->restartOcserv($t);
        $this->menu('oc');
    }

    public function chocdomain($domain)
    {
        $oc = $this->getHashSubdomain('oc');
        $c  = file_get_contents('/config/ocserv.conf');
        $t  = preg_replace('~^default-domain[^\n]+~sm', "default-domain = $oc.$domain", $c);
        $this->restartOcserv($t);
    }

    public function chocpass($pass)
    {
        $pac = $this->getPacConf();
        $pac['ocserv'] = $pass;
        $this->setPacConf($pac);
        $clients = $this->getClientsOc();
        foreach ($clients as $k => $v) {
            $this->dockerExec("echo '$pass' | ocpasswd -c /etc/ocserv/ocserv.passwd $v", 'oc');
        }
        $this->restartOcserv(file_get_contents('/config/ocserv.conf'));
        $this->menu('oc');
    }

    public function sspwdch($pass, $nomenu = false)
    {
        $this->dockerExec('pkill sslocal', 'proxy');
        $this->dockerExec('pkill ssserver', 'ss');
        $c = $this->getSSConfig();
        $l = $this->getSSLocalConfig();
        $c['password'] = $l['password'] = $pass;
        file_put_contents('/config/ssserver.json', json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        file_put_contents('/config/sslocal.json', json_encode($l, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->dockerExec('ssserver -v -d -c /config.json', 'ss');
        $this->dockerExec('sslocal -v -d -c /config.json', 'proxy');

        if (empty($nomenu)) {
            $this->menu('ss');
        }
    }

    public function v2ray()
    {
        $this->dockerExec('pkill sslocal', 'proxy');
        $this->dockerExec('pkill ssserver', 'ss');
        $ssl = $this->nginxGetTypeCert();
        $c = $this->getSSConfig();
        $l = $this->getSSLocalConfig();
        $p = $this->getPorts();
        $domain = $this->getPacConf()['domain'] ?: $this->ip;
        if ($c['plugin']) {
            unset($c['plugin']);
            unset($c['plugin_opts']);
            unset($l['plugin']);
            unset($l['plugin_opts']);
            $l['server']      = 'ss';
            $l['server_port'] = (int) $p['ss']['port'];
            $c['server_port'] = (int) $p['ss']['port'];
        } else {
            $c['plugin']      = 'v2ray-plugin';
            $c['plugin_opts'] = 'server;loglevel=none';
            $l['server']      = 'up';
            $l['server_port'] = $ssl ? 443 : 80;
            $l['plugin']      = 'v2ray-plugin';
            $l['plugin_opts'] = ($ssl ? 'tls;' : '') . "fast-open;path=/v2ray;host=$domain";
        }
        file_put_contents('/config/ssserver.json', json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        file_put_contents('/config/sslocal.json', json_encode($l, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->dockerExec('ssserver -v -d -c /config.json', 'ss');
        $this->dockerExec('sslocal -v -d -c /config.json', 'proxy');
        $this->menu('ss');
    }

    public function rename(int $client, $page)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter the title:",
            $this->input['message_id'],
            reply: 'enter the title:',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'renameClient',
            'args'           => [$client, $page],
        ];
    }

    public function timer(int $client, $page)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter time like https://www.php.net/manual/ru/function.strtotime.php:",
            $this->input['message_id'],
            reply: 'enter time like https://www.php.net/manual/ru/function.strtotime.php:',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'timerClient',
            'args'           => [$client, $page],
        ];
    }

    public function importList($type)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send the export file:",
            $this->input['message_id'],
            reply: 'send the export file:',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'importListFile',
            'args'           => [$type],
        ];
    }

    public function importListFile($message, $type)
    {
        $r    = $this->request('getFile', ['file_id' => $this->input['file_id']]);
        $f    = file_get_contents($this->file . $r['result']['file_path']);
        $list = [];
        if (!empty($f)) {
            foreach (explode("\n", $f) as $v) {
                if (!empty($s = trim($v))) {
                    $t = explode(';', $s);
                    if ($type == 'hosts') {
                        // hosts.csv: домен;ip — проверяем обе части, иначе строка пропускается
                        $domain = strtolower(trim((string) $t[0]));
                        $ip     = trim((string) ($t[1] ?? ''));
                        if ($this->validHost($domain, $ip)) {
                            $list[$domain] = $ip;
                        }
                    } elseif ($type == 'rulessetlist') {
                        if (!empty($this->parseRuleSetKey((string) $t[0]))) {
                            $list[$t[0]] = (bool) $t[1];
                        }
                    } elseif ($type == 'externaloutbounds') {
                        if (!empty($link = $this->normalizeOutbound($t[0]))) {
                            $list[$link] = (bool) ($t[1] ?? false);
                        }
                    } elseif (in_array($type, ['includelist', 'subnetlist', 'processlist', 'packagelist'], true)) {
                        $value       = trim((string) ($t[1] ?? ''));
                        // значение может быть id узла (ext:<hash>) или ссылкой старого формата
                        $list[$t[0]] = (str_starts_with($value, 'ext:') || str_contains($value, '://')) ? $value : (bool) $value;
                    } else {
                        $value       = trim((string) ($t[1] ?? ''));
                        // server routes: 'warp' / id узла / ссылка — это не bool
                        $list[$t[0]] = ($value === 'warp' || str_starts_with($value, 'ext:') || str_contains($value, '://')) ? $value : (bool) $value;
                    }
                }
            }
            if ($type == 'hosts' && empty($list)) {
                $this->send(
                    $this->input['chat'],
                    "@{$this->input['username']} " . $this->i18n('invalid hosts'),
                    $this->input['message_id'],
                );
                $this->xtlshosts();
                return;
            }
            if ($type == 'hosts') {
                ksort($list);
            }
            $p        = $this->getPacConf();
            $p[$type] = $list;
            $this->setPacConf($p);
            // список заменён целиком — фильтр поиска больше не нужен
            $this->listFilterSet((string) $type, '');
        }
        $this->backXtlsList($type);
    }

    public function timerClient(string $time, int $client)
    {
        $clients = $this->readClients();
        if ($clients[$client]['# off']) {
            $this->switchClient($client);
            $clients = $this->readClients();
        }
        $server = $this->readConfig();
        switch (true) {
            case preg_match('~^0$~', $time):
                unset($clients[$client]['interface']['## time']);
                foreach ($server['peers'] as $k => $v) {
                    if ($v['AllowedIPs'] == $clients[$client]['interface']['Address']) {
                        unset($server['peers'][$k]['## time']);
                    }
                }
                break;
            default:
                $date = date('Y-m-d H:i:s', strtotime($time));
                $clients[$client]['interface']['## time'] = $date;
                foreach ($server['peers'] as $k => $v) {
                    if ($v['AllowedIPs'] == $clients[$client]['interface']['Address']) {
                        $server['peers'][$k]['## time'] = $date;
                    }
                }
                break;
        }
        $this->saveClients($clients);
        $this->restartWG($this->createConfig($server));
        $this->menu('client', implode('_', $_SESSION['reply'][$this->input['reply']]['args']));
    }

    public function cron()
    {
        $period = 10;
        while (true) {
            // разовая миграция списков на id узла (внутри стоит флаг, повторно не работает)
            $this->migrateListTargets();
            $this->shutdownClient();
            $this->shutdownClientXr();
            $this->checkVersion();
            $this->checkBackup();
            // ретенцию логов держит Loki (limits_config.retention_period в config/loki.yaml),
            // чистить и ротировать файлы в /logs больше не нужно
            $this->checkResetXrayStats();
            $this->checkCert();
            $this->autoAnalyzeLogs();
            $this->xrayStatsUser();
            // виджет нагрузки: html ушёл при старте, здесь обновляем только состояние (раз в 10 с)
            $this->updateMetricsWidget();
            sleep($period);
        }
    }

    public function xrayStatsUser()
    {
        if (empty($this->time_xray_stats) || time() - $this->time_xray_stats > 60) {
            $this->time_xray_stats = time();
            try {
                $x   = $this->getXray();
                $all = $x['inbounds'][0]['settings']['clients'] ?? [];
                // один запрос вместо 2 + 2N вызовов docker exec
                [$td, $tu, $tmp] = $this->readXrayCounters($all);
                // запись через транзакцию: global читается под блокировкой, поэтому сброс из меню не затирается
                $this->updateXrayStats(function (array $p) use ($td, $tu, $tmp) {
                    $p['session'] = [
                        'download' => $td,
                        'upload'   => $tu,
                    ];
                    if (!empty($tmp)) {
                        $users = [];
                        foreach ($tmp as $k => $v) {
                            $users[$k] = [
                                'session' => [
                                    'download' => $v['download'],
                                    'upload'   => $v['upload'],
                                ],
                                'global' => [
                                    'download' => $p['users'][$k]['global']['download'] ?? 0,
                                    'upload'   => $p['users'][$k]['global']['upload'] ?? 0,
                                ],
                            ];
                        }
                        $p['users'] = $users;
                    }
                    return $p;
                });
            } catch (\Throwable $th) {
            }
        }
    }

    // текущие счётчики ядра: [download, upload, [индекс клиента => [download, upload]]]
    public function readXrayCounters(array $clients): array
    {
        $stats = json_decode($this->dockerExecOut(
            'xray api statsquery --server=127.0.0.1:8080 -pattern ' . escapeshellarg('>>>') . ' 2>&1',
            'xr'
        ), true)['stat'] ?? null;

        if (is_array($stats)) {
            $td = $tu = 0;
            $by = [];
            foreach ($stats as $s) {
                $name  = (string) ($s['name'] ?? '');
                $value = (int) ($s['value'] ?? 0);
                if (preg_match('~^inbound>>>vless_tls>>>traffic>>>(uplink|downlink)$~', $name, $m)) {
                    if ($m[1] === 'uplink') {
                        $tu = $value;
                    } else {
                        $td = $value;
                    }
                } elseif (preg_match('~^user>>>(.+)>>>traffic>>>(uplink|downlink)$~', $name, $m)) {
                    $by[$m[1]][$m[2] === 'uplink' ? 'upload' : 'download'] = $value;
                }
            }
            $list = [];
            foreach ($clients as $k => $v) {
                $mail     = (string) ($v['email'] ?? '');
                $list[$k] = [
                    'download' => $by[$mail]['download'] ?? 0,
                    'upload'   => $by[$mail]['upload'] ?? 0,
                ];
            }
            return [$td, $tu, $list];
        }

        // фолбэк на поштучные запросы: если в сборке xray нет statsquery
        $td = $this->xrayStatValue('inbound>>>vless_tls>>>traffic>>>downlink') ?? 0;
        $tu = $this->xrayStatValue('inbound>>>vless_tls>>>traffic>>>uplink') ?? 0;
        $list = [];
        foreach ($clients as $k => $v) {
            $mail     = (string) ($v['email'] ?? '');
            $list[$k] = [
                'download' => $this->xrayStatValue("user>>>{$mail}>>>traffic>>>downlink") ?? 0,
                'upload'   => $this->xrayStatValue("user>>>{$mail}>>>traffic>>>uplink") ?? 0,
            ];
        }
        return [$td, $tu, $list];
    }

    public function autoAnalyzeLogs()
    {
        try {
            $pac = $this->getPacConf();
            if (!empty($pac['autoscan'])) {
                require __DIR__ . '/config.php';
                if (!empty($c['admin']) && (empty($this->time3) || ((time() - $this->time3) > $pac['autoscan_timeout']))) {
                    $this->time3 = time();
                    $r = $this->analysisIp(return: 1);
                    if (!empty($r)) {
                        foreach ($r as $k => $v) {
                            foreach ($v as $i) {
                                $t[$i['title']][$k] = 1;
                            }
                        }
                        foreach ($t as $k => $v) {
                            $text .= "\n" . count($v) . " $k";
                        }
                        if (!empty($pac['autodeny'])) {
                            $this->denyIp(array_keys($r));
                            $ban = count(array_keys($r));
                            foreach (array_keys($r) as $v) {
                                $ips[] = [[
                                    'text'          => $v,
                                    'callback_data' => "/searchLogs $v",
                                ]];
                            }
                        }
                        if ($pac['silence'] == 0 || $pac['silence'] == 1) {
                            foreach ($c['admin'] as $k => $v) {
                                $this->send($v, "suspicious ips found: $text" . ($ban ? "\nbanned:$ban" : ''), button: $ips ?: [[
                                    [
                                        'text'          => $this->i18n('analyze'),
                                        'callback_data' => '/analysisIp',
                                    ],
                                ]], disable_notification: $pac['silence'] ? true : false);
                            }
                        }
                    }
                }
            }
        } catch (Exception $e) {
            error_log('autoAnalyzeLogs: ' . $e->getMessage());
        }
    }

    public function checkBackup()
    {
        $c = $this->getPacConf();
        if (!empty($c['backup'])) {
            $now = time();
            [$start, $period] = explode('/', $c['backup']);
            $start  = strtotime(trim($start));
            $period = strtotime(trim($period), 0);

            if (
                !empty($start)
                && !empty($period)
                && $now >= $start
            ) {
                // Вычисляем, сколько полных периодов прошло с момента start
                $elapsed = $now - $start;
                $periodsElapsed = floor($elapsed / $period);

                // Время последнего планового бэкапа
                $lastScheduledBackup = $start + ($periodsElapsed * $period);

                // Проверяем, делали ли уже бэкап в этом периоде
                $lastBackupTime = $c['last_backup_time'] ?? 0;

                // Если последний бэкап был сделан до начала текущего периода - делаем бэкап
                if ($lastBackupTime < $lastScheduledBackup) {
                    $this->patchPacConf(['last_backup_time' => $now]);
                    $this->pinBackup();
                }
            }
        }
    }

    public function checkResetXrayStats()
    {
        $pac = $this->getPacConf();
        if (!empty($pac['reset_monthly'])) {
            $now    = time();
            $start  = strtotime('first day of previous month midnight');
            $period = strtotime('1 month', 0);

            if (
                !empty($start)
                && !empty($period)
                && $now >= $start
            ) {
                // Вычисляем, сколько полных периодов прошло с момента start
                $elapsed = $now - $start;
                $periodsElapsed = floor($elapsed / $period);

                // Время последнего планового сброса статистики
                $lastScheduledReset = $start + ($periodsElapsed * $period);

                // Проверяем, делали ли уже сброс в этом периоде
                $lastResetTime = $pac['last_reset_xray_time'] ?? 0;

                // Если последний сброс был сделан до начала текущего периода - делаем сброс
                if ($lastResetTime < $lastScheduledReset) {
                    $this->patchPacConf(['last_reset_xray_time' => $now]);
                    $this->resetXrStats(1);
                    require __DIR__ . '/config.php';
                    foreach ($c['admin'] as $admin) {
                        $this->send($admin, "vless: reset stats");
                    }
                }
            }
        }
    }

    public function cleanQueue(): void
    {
        // deleteWebhook при отсутствии вебхука отвечает 400 "Webhook is already deleted"
        $info = $this->request('getWebhookInfo', []);
        if (!empty($info['result']['url'])) {
            $this->request('deleteWebhook', []);
        }
        $r = $this->request('getUpdates', ['offset' => -1]);
    }

    public function pinAdmin($pin, $unpin = false)
    {
        require __DIR__ . '/config.php';
        if ($unpin) {
            return $this->unpin($c['admin'][0], $pin);
        } else {
            return $this->pin($c['admin'][0], $pin);
        }
    }

    public function pinBackup($file = false)
    {
        require __DIR__ . '/config.php';
        $conf = $this->getPacConf();
        $bot  = preg_replace('~[\W]~iu', '_', $this->request('getMyName', [])['result']['name']);
        $json = $this->export();
        if (!empty($file)) {
            file_put_contents($file, $json);
        }
        if (!empty($conf['pinbackup'])) {
            $this->pinAdmin($conf['pinbackup'], 1);
        }
        $conf['pinbackup'] = $this->upload("{$bot}_export_" . date('d_m_Y_H_i') . '.json', $json, $c['admin'][0])['result']['message_id'];
        $this->setPacConf($conf);
        $this->pinAdmin($conf['pinbackup']);
    }

    // строки changelog. \R без /u разбирает текст побайтово и считает переводом строки байт
    // 0x85 (NEL), а в UTF-8 это вторая половина «х» (0xD1 0x85): строка рвалась на каждой «х»,
    // кусок до неё кончался висящим байтом и отбрасывался как битый UTF-8, а остаток уходил
    // обрывком с середины фразы («сохраняются» -> «раняются», «хелпер» -> «елпер»). Поэтому
    // разбор только с /u; не-UTF-8 тело (зеркало/прокси перекодировал changelog в cp1251)
    // один раз пробуем перечитать как cp1251, иначе режем по \r\n и бракуем строки поштучно.
    protected function versionLines(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string) $text);
        if (mb_check_encoding($text, 'UTF-8')) {
            $lines = preg_split('~\R~u', $text);
            return is_array($lines) ? $lines : explode("\n", $text);
        }
        $lines = explode("\n", $text);
        // кириллицы в валидном UTF-8 нет ни в одной строке — тело перекодировано целиком
        $cyrillic = 0;
        foreach ($lines as $line) {
            if (preg_match('~\p{Cyrillic}~u', $line)) {
                $cyrillic++;
            }
        }
        if ($cyrillic === 0) {
            $fixed = @mb_convert_encoding($text, 'UTF-8', 'Windows-1251');
            if (is_string($fixed) && $fixed !== '' && mb_check_encoding($fixed, 'UTF-8') && preg_match('~\p{Cyrillic}~u', $fixed)) {
                error_log('checkVersion: remote version decoded as windows-1251');
                return explode("\n", $fixed);
            }
        }
        return $lines;
    }

    // версия из шапки changelog: «08.12.2026 v2.31.4» -> «2.31.4» (после номера может быть
    // текст — у 2.31 там предупреждение «ВНИМАНИЕ!!! …», поэтому $ в шаблоне не ставим)
    protected function versionHeader(string $text): string
    {
        foreach ($this->versionLines($text) as $line) {
            if (preg_match('~^\s*\d{2}\.\d{2}\.\d{4}\s+v?([0-9]+(?:\.[0-9]+)*)\b~', $line, $m)) {
                return $m[1];
            }
        }
        return '';
    }

    // ветка для сравнения с апстримом: detached HEAD («обновился ручками на тег») не годится
    // для raw-ссылки — тогда берём ветку, на которую переключает встроенный апдейт
    protected function updateBranch(): string
    {
        $b = trim((string) exec('git -C / rev-parse --abbrev-ref HEAD'));
        if ($b !== '' && $b !== 'HEAD') {
            return $b;
        }
        $b = trim((string) @file_get_contents('/update/branch'));
        return $b !== '' ? $b : 'dev';
    }

    // changelog удалённой ветки (curl с таймаутами: file_get_contents висел на весь socket timeout)
    protected function remoteVersion(string $branch): string
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => 'https://raw.githubusercontent.com/mercurykd/vpnbot/' . rawurlencode($branch) . '/version',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 8,
        ]);
        $r = curl_exec($ch);
        curl_close($ch);
        if (!is_string($r)) {
            return '';
        }
        // тело не в UTF-8 (зеркало/прокси перекодировал changelog в cp1251 и подобное):
        // пишем это в лог, а такие строки отбрасывает versionBlocks(), чтобы уведомление ушло
        if ($r !== '' && !mb_check_encoding($r, 'UTF-8')) {
            error_log('checkVersion: remote version is not valid utf-8 (' . strlen($r) . ' bytes)');
        }
        return $r;
    }

    // «08.12.2026 v2.31 ВНИМАНИЕ!!! …» -> ['08.12.2026', 'ВНИМАНИЕ!!! …']: хвост шапки это
    // предупреждение о релизе (у 2.31 — про обновление без доступа к серверу), терять нельзя
    protected function versionHead(string $line): array
    {
        if (!preg_match('~^\s*(\d{2}\.\d{2}\.\d{4})\s+v?[0-9]+(?:\.[0-9]+)*\s*(.*)$~', $line, $m)) {
            return ['', ''];
        }
        return [$m[1], trim($m[2])];
    }

    // блоки changelog выше текущей версии: версия, дата, предупреждение из шапки и пункты.
    // Раньше отдавались первые 10 строк: один пункт это 200-450 символов, поэтому текст
    // обрывался посреди версии, а версии шли сплошняком. found = false значит, что своей
    // версии в удалённом файле нет (другая ветка / свой changelog) — тогда показываем номер.
    // Строки с битым UTF-8 не берём: htmlspecialchars() на таком тексте возвращает '' (без
    // ENT_SUBSTITUTE), telegram отклоняет пустой текст и уведомление теряется.
    protected function versionBlocks(string $remote, string $current): array
    {
        if ($current === '' || $remote === '') {
            return ['found' => false, 'blocks' => []];
        }
        $blocks = [];
        $block  = null;
        foreach ($this->versionLines($remote) as $line) {
            if (!mb_check_encoding($line, 'UTF-8')) {
                error_log('checkVersion: changelog line is not valid utf-8, skipped');
                continue;
            }
            $version = $this->versionHeader($line);
            if ($version !== '') {
                if ($version === $current) {
                    // блок предыдущей (более новой) версии уже собран целиком — отдаём его
                    if ($block !== null) {
                        $blocks[] = $block;
                    }
                    return ['found' => true, 'blocks' => $blocks];
                }
                if ($block !== null) {
                    $blocks[] = $block;
                }
                [$date, $notice] = $this->versionHead($line);
                $block = [
                    'version' => $version,
                    'date'    => $date,
                    'notice'  => $notice,
                    'items'   => [],
                ];
                continue;
            }
            if (trim($line) === '') {
                continue;
            }
            // текст до первой шапки (приписка сверху) — своим блоком без номера
            $block ??= ['version' => '', 'date' => '', 'notice' => '', 'items' => []];
            $block['items'][] = trim($line);
        }
        if ($block !== null) {
            $blocks[] = $block;
        }
        return ['found' => false, 'blocks' => $blocks];
    }

    // пункт changelog в разметке телеграма: «- » -> «• », ведущая «тема» пункта (до первого
    // «: », если она короткая) — жирным. Всё остальное экранируется: в changelog бывают
    // «<узел>» и «>= 26.9.8», а с parse_mode HTML такое сообщение telegram отклоняет целиком
    protected function versionItemText(string $item): string
    {
        $item = (string) preg_replace('~^[-*•]\s+~u', '• ', trim($item));
        $item = htmlspecialchars($item, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // «xray/clash: REALITY …» -> «<b>xray/clash:</b> REALITY …»; двоеточие в URL
        // (https://…) и длинные куски темы не трогаем
        if (preg_match('~^(•\s+)?([^:]{2,60}):\s~u', $item, $m) && stripos($m[2], 'http') === false) {
            $item = $m[1] . '<b>' . $m[2] . ':</b>' . mb_substr($item, mb_strlen($m[1] . $m[2] . ':', 'UTF-8'), null, 'UTF-8');
        }
        return $item;
    }

    // одна версия: «<b>v2.32</b> · 10.12.2026», предупреждение из шапки, пункты списком
    protected function versionBlockText(array $block): string
    {
        $lines = [];
        if ($block['version'] !== '') {
            $lines[] = '<b>v' . $block['version'] . '</b>' . ($block['date'] !== '' ? ' · ' . $block['date'] : '');
        }
        if ($block['notice'] !== '') {
            $lines[] = '⚠ <i>' . htmlspecialchars($block['notice'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</i>';
        }
        foreach ($block['items'] as $item) {
            $lines[] = $this->versionItemText($item);
        }
        return implode("\n", $lines);
    }

    // сводка «все версии новее текущей»: шапка с числом версий, дальше блок на версию.
    // Режем на сообщения ТОЛЬКО по границам версий (версия не рвётся посередине); больше
    // $max сообщений не шлём — остаток отдаём строкой «и ещё N версий» и кнопкой changelog
    protected function versionUpdateMessages(array $blocks, string $current, string $last = ''): array
    {
        $limit = 3500; // символов в сообщении: лимит телеграма 4096, длиннее всё равно режет splitText
        $max   = 6;    // столько сообщений подряд в чат — уже предел вежливости
        $first = $blocks[0];
        $top   = $first['version'] !== '' ? $first['version'] : ($last !== '' ? $last : $current);
        $head  = '🆕 v' . $current . ' → v' . $top
            . "\n" . $this->i18n('new versions') . ': ' . count($blocks);
        $chunks = [];
        $buf    = $head;
        $used   = mb_strlen($head, 'UTF-8');
        foreach ($blocks as $k => $block) {
            $part = $this->versionBlockText($block);
            $len  = mb_strlen($part, 'UTF-8');
            $sep  = $buf === '' ? 0 : 2;
            if ($buf !== '' && $used + $sep + $len > $limit) {
                if (count($chunks) + 1 >= $max) {
                    $chunks[] = $buf . "\n\n" . $this->i18n('and more versions') . ': ' . (count($blocks) - $k);
                    return $this->versionChunkLabels($chunks, $current, $top);
                }
                $chunks[] = $buf;
                $buf      = '';
                $used     = 0;
                $sep      = 0;
            }
            $buf  .= str_repeat("\n", $sep) . $part;
            $used += $sep + $len;
        }
        $chunks[] = $buf;
        return $this->versionChunkLabels($chunks, $current, $top);
    }

    // продолжения без шапки непонятны (какая версия, сколько ещё) — подписываем «N/M»
    protected function versionChunkLabels(array $chunks, string $current, string $top): array
    {
        $total = count($chunks);
        if ($total > 1) {
            foreach ($chunks as $i => $chunk) {
                if ($i > 0) {
                    $chunks[$i] = '🆕 v' . $current . ' → v' . $top . ' (' . ($i + 1) . '/' . $total . ")\n" . $chunk;
                }
            }
        }
        return $chunks;
    }

    public function checkVersion()
    {
        try {
            require __DIR__ . '/config.php';
            if (empty($c['admin']) || (!empty($this->time) && (time() - $this->time) <= 3600)) {
                return;
            }
            $this->time = time();
            $current    = $this->versionHeader((string) @file_get_contents('/version'));
            if ($current === '') {
                return;
            }
            $remote = $this->remoteVersion($this->updateBranch());
            $last   = $this->versionHeader($remote);
            $pac    = $this->getPacConf();
            // уведомляем только если удалённая версия СТРОГО новее. Раньше сравнивалось
            // содержимое файла целиком, а «diff» считался как разница числа строк —
            // при локальном changelog'е длиннее удалённого (свои строки, ветка отстала,
            // чекаут тега) array_slice получал отрицательную длину и бот присылал
            // «есть обновление» со всем changelog сразу после ручного обновления
            if ($last === '' || !version_compare($last, $current, '>')) {
                if (!empty($pac['updversion'])) {
                    $this->patchPacConf(['updversion' => null]);
                }
                return;
            }
            // та же версия уже показывалась (в т.ч. до рестарта) — не повторяем
            if (($pac['updversion'] ?? '') === $last) {
                return;
            }
            $parsed   = $this->versionBlocks($remote, $current);
            $messages = $parsed['found'] && !empty($parsed['blocks'])
                ? $this->versionUpdateMessages($parsed['blocks'], $current, $last)
                : [];
            if (empty($messages)) {
                // своей версии в удалённом файле нет (другая ветка / свой changelog)
                $messages = ['new version: ' . $last];
            }
            exec('timeout 20 git -C / fetch 2>/dev/null');
            $sent  = false;
            $lastI = count($messages) - 1;
            foreach ($c['admin'] as $k => $v) {
                foreach ($messages as $i => $text) {
                    // changelog может содержать < > (например «<узел>») — при parse_mode HTML
                    // такое сообщение telegram отклоняет целиком; кнопки — на последнем сообщении
                    $r = $this->send($v, $text, 0, $i === $lastI ? [
                        [
                            [
                                'text'    => 'changelog',
                                'web_app' => ['url' => "https://raw.githubusercontent.com/mercurykd/vpnbot/" . rawurlencode($this->updateBranch()) . "/version"],
                            ],
                            [
                                'text'          => $this->i18n('update bot'),
                                'callback_data' => "/applyupdatebot",
                            ],
                        ]
                    ] : false);
                    if (!empty($r['ok'])) {
                        $sent = true;
                    }
                }
            }
            // метку «показали» ставим только после успешной отправки: раньше она писалась до
            // неё, и одна неудачная отправка (пустой текст, сеть) глушила уведомление до
            // следующей версии — в меню оставалось только «have updates»
            if ($sent) {
                $this->patchPacConf(['updversion' => $last]);
            }
            if (!empty($pac['autoupdate'])) {
                $this->input['chat'] = $this->input['from'] = $c['admin'][0];
                $this->applyupdatebot();
            }
        } catch (Throwable $e) {
            error_log('checkVersion: ' . $e->getMessage());
        }
    }

    public function checkCert()
    {
        try {
            require __DIR__ . '/config.php';
            if (!empty($c['admin']) && date('H') == 12 && (empty($this->time2) || ((time() - $this->time2) > 4600))) {
                $this->time2 = time();
                $cert = $this->expireCert();
                if (!empty($cert) && $cert - 60 * 60 * 24 * 14 < time()) {
                    foreach ($c['admin'] as $k => $v) {
                        $this->send($v, "certificate expire: " . date('Y-m-d H:i:s', $cert));
                    }
                }
            }
        } catch (Exception $e) {
        }
    }

    public function getTime(int $seconds)
    {
        $seconds = ($seconds - time()) > 0 ? $seconds - time() : 0;
        $items   = [
            'Y' => [
                'diff' => 1970,
                'sign' => 'y',
            ],
            'm' => [
                'diff' => 1,
                'sign' => 'mon',
            ],
            'd' => [
                'diff' => 1,
                'sign' => 'd',
            ],
            'H' => [
                'diff' => 0,
                'sign' => 'h',
            ],
            'i' => [
                'diff' => 0,
                'sign' => 'min',
            ],
            's' => [
                'diff' => 0,
                'sign' => 's',
            ],
        ];
        $text = '';
        foreach ($items as $k => $v) {
            if (($t = gmdate($k, $seconds) - $v['diff']) > 0) {
                $text .= " $t{$v['sign']}";
                if (!empty($i)) {
                    break;
                }
                $i++;
            }
        }
        return trim($text) ?: '♾';
    }

    public function shutdownClient()
    {
        try {
            for ($i = 0; $i < 2; $i++) {
                $clients = $this->readClients($i);
                if ($clients) {
                    foreach ($clients as $k => $v) {
                        if (!empty($v['interface']['## time'])) {
                            if (strtotime($v['interface']['## time']) < time()) {
                                $this->switchClient($k, 0, $i);
                            }
                        }
                    }
                }
            }
        } catch (Exception $e) {
        }
    }

    public function shutdownClientXr()
    {
        try {
            $c = $this->getXray();
            foreach ($c['inbounds'][0]['settings']['clients'] as $k => $v) {
                if (!empty($v['time']) && ($v['time'] < time())) {
                    $this->switchXr($k, 1);
                }
            }
        } catch (Exception $e) {
        }
    }

    public function renameClient(string $name, int $client)
    {
        $clients = $this->readClients();
        $clients[$client]['interface']['## name'] = $name;
        $this->saveClients($clients);
        $server = $this->readConfig();
        foreach ($server['peers'] as $k => $v) {
            if ($v['AllowedIPs'] == $clients[$client]['interface']['Address']) {
                $server['peers'][$k]['## name'] = $name;
            }
        }
        $this->restartWG($this->createConfig($server));
        $this->menu('client', implode('_', $_SESSION['reply'][$this->input['reply']]['args']));
    }

    public function readClients(?int $instance = null): array
    {
        $file = $this->wgInstance($instance) ? $this->clients1 : $this->clients;
        return json_decode((string) @file_get_contents($file), true) ?: [];
    }

    public function export()
    {
        $wg = [
            'server'  => $this->readConfig(0),
            'clients' => json_decode(file_get_contents($this->clients), true) ?: [],
        ];
        $wg1 = [
            'server'  => $this->readConfig(1),
            'clients' => json_decode(file_get_contents($this->clients1), true) ?: [],
        ];
        $conf = [
            'wg'  => $wg,
            'wg1' => $wg1,
            'ad'  => yaml_parse_file($this->adguard),
            'pac' => $this->getPacConf(),
            'hwid' => file_exists($this->hwid) ? (json_decode(file_get_contents($this->hwid), true) ?: []) : [],
            'ssl' => file_exists('/certs/cert_private') && preg_match('~BEGIN PRIVATE KEY~', file_get_contents('/certs/cert_private')) ? [
                'private' => file_get_contents('/certs/cert_private'),
                'public'  => file_get_contents('/certs/cert_public'),
            ] : false,
            'dnstt' => file_exists('/config/dnstt/server.key') ? [
                'private' => file_get_contents('/config/dnstt/server.key'),
                'public'  => file_get_contents('/config/dnstt/server.pub'),
            ] : false,
            'mtproto'       => file_get_contents('/config/mtprotosecret'),
            'mtprotodomain' => file_get_contents('/config/mtprotodomain'),
            'mtprotoadtag'  => file_exists('/config/mtprotoadtag') ? file_get_contents('/config/mtprotoadtag') : '',
            'xray'          => $this->getXray(),
            'hy'            => yaml_parse_file('/config/hysteria.yaml'),
            'oc'            => file_get_contents('/config/ocserv.conf'),
            'ocu'           => file_get_contents('/config/ocserv.passwd'),
            'ss'            => $this->getSSConfig(),
            'sl'            => $this->getSSLocalConfig(),
            'xraystats'     => $this->getXrayStats(),
        ];
        return json_encode($conf, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function import()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send the export file:",
            $this->input['message_id'],
            reply: 'send the export file:',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'importFile',
            'args'           => [],
        ];
    }

    public function importFile($file = false)
    {
        $switch_amnezia    = 0;
        $switch_wg1amnezia = 0;
        if (!empty($file)) {
            $json = json_decode(file_get_contents($file), true);
        } else {
            $r    = $this->request('getFile', ['file_id' => $this->input['file_id']]);
            $json = json_decode(file_get_contents($this->file . $r['result']['file_path']), true);
        }
        if (empty($json) || !is_array($json)) {
            $this->answer($this->input['callback_id'], 'error', true);
        } else {
            // certs
            if (!empty($json['ssl'])) {
                $out[] = 'update certificates';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                file_put_contents('/certs/cert_private', $json['ssl']['private']);
                file_put_contents('/certs/cert_public', $json['ssl']['public']);
            }
            // pac
            if (!empty($json['pac']) && is_array($json['pac'])) {
                $out[] = 'update pac';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                if (!empty($this->getPacConf()['amnezia']) != !empty($json['pac']['amnezia'])) {
                    $switch_amnezia = 1;
                }
                if (!empty($this->getPacConf()['wg1_amnezia']) != !empty($json['pac']['wg1_amnezia'])) {
                    $switch_wg1amnezia = 1;
                }
                $this->setPacConf($json['pac']);
                $out[] = 'update naiveproxy';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $this->restartNaive();
                $this->pacUpdate('1');
            }
            // wg
            if (!empty($json['wg'])) {
                $out[] = 'update wireguard';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $this->saveClients((array) ($json['wg']['clients'] ?? []), 0);
                $this->restartWG($this->createConfig((array) ($json['wg']['server'] ?? []), 0), $switch_amnezia, 0);
                $this->iptablesWG(0);
            }
            // wg1
            if (!empty($json['wg1'])) {
                $out[] = 'update wireguard 1';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $this->saveClients((array) ($json['wg1']['clients'] ?? []), 1);
                $this->restartWG($this->createConfig((array) ($json['wg1']['server'] ?? []), 1), $switch_wg1amnezia, 1);
                $this->iptablesWG(1);
            }
            // ad
            if (!empty($json['ad'])) {
                $out[] = 'update adguard';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $this->stopAd();
                yaml_emit_file($this->adguard, $json['ad']);
                $this->startAd();
            }
            // ss
            if (!empty($json['ss'])) {
                $out[] = 'update shadowsocks server';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $this->dockerExec('pkill ssserver', 'ss');
                file_put_contents('/config/ssserver.json', json_encode($json['ss'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $this->dockerExec('ssserver -v -d -c /config.json', 'ss');
            }
            // sl
            if (!empty($json['sl'])) {
                $out[] = 'update shadowsocks proxy';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $this->dockerExec('pkill sslocal', 'proxy');
                file_put_contents('/config/sslocal.json', json_encode($json['sl'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $this->dockerExec('sslocal -v -d -c /config.json', 'proxy');
            }
            // mtproto
            if (!empty($json['mtproto'])) {
                $out[] = 'update mtproto';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                file_put_contents('/config/mtprotosecret', $json['mtproto']);
                file_put_contents('/config/mtprotodomain', $json['mtprotodomain'] ?: '');
                file_put_contents('/config/mtprotoadtag', trim($json['mtprotoadtag'] ?? ''));
                $this->restartTG();
            }
            // hwid
            if (array_key_exists('hwid', $json)) {
                $out[] = 'update hwid devices';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $data = is_array($json['hwid']) ? $json['hwid'] : [];
                file_put_contents($this->hwid, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            // xray
            if (!empty($json['xray'])) {
                $out[] = 'update xray';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $this->restartXray($json['xray']);
                $this->adguardXrayClients();
                $this->setUpstreamDomain(($json['pac']['transport'] ?? '') != 'Reality' ? 't' : ($json['pac']['reality']['domain'] ?: $json['xray']['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0]));
            }
            // xraystats
            if (!empty($json['xraystats'])) {
                $out[] = 'update xray stats';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $this->setXrayStats($json['xraystats']);
            }
            // ocserv
            if (!empty($json['oc'])) {
                $out[] = 'update ocserv';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                if (isset($json['ocu'])) {
                    file_put_contents('/config/ocserv.passwd', $json['ocu']);
                }
                $this->restartOcserv($json['oc']);
            }
            // hysteria
            if (!empty($json['hy'])) {
                $out[] = 'update hysteria';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                yaml_emit_file('/config/hysteria.yaml', $json['hy']);
                $this->restartHysteria();
            }
            if (!empty($json['pac']['domain'])) {
                $this->setUpstreamDomainOcserv($json['pac']['domain']);
                $this->setUpstreamDomainNaive($json['pac']['domain']);
            }
            // dnstt
            if (!empty($json['dnstt'])) {
                $out[] = 'update dnstt certificates';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                file_put_contents('/config/dnstt/server.key', $json['dnstt']['private']);
                file_put_contents('/config/dnstt/server.pub', $json['dnstt']['public']);
            }
            // nginx
            $out[] = 'reset nginx';
            $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));

            $this->cloakNginx();
            // base_path релея должен совпасть с хешем, который только что записан в nginx
            $this->restartTGWeb();

            $out[] = "end import";
            $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
            $this->language = ($this->getPacConf()['language'] ?? '') ?: 'en';
            $this->limit    = $this->paginateLimit();
            if (empty($file)) {
                sleep(3);
                $this->menu();
            }
        }
    }

    public function dw($u, $t)
    {
        $pac                    = $this->getPacConf();
        $c                      = $this->getXray()['inbounds'][0]['settings']['clients'][$u];
        $_GET['s']              = $c['id'];
        $_GET['t']              = $t;
        $_SERVER['SERVER_NAME'] = $this->getDomain($pac['transport'] != 'Reality');
        $conf                   = $this->subscription(1);
        $this->sendFile($this->input['from'], new CURLStringFile($conf, $c['email'] . ($t == 'cl' ? '_mihomo.yaml' :($t == 'si' ? '_singbox.json' : '_v2ray.json'))));
    }

    public function downloadPeer($client)
    {
        $cl     = $client;
        $client = $this->readClients()[$client];
        $name   = $this->getName($client['interface']);
        $code   = $this->createConfig($client);
        $this->upload(preg_replace(['~\s+~', '~\(|\)~'], ['_', ''], $name) . ".conf", $code);
        if ($this->getPacConf()['blinkmenu']) {
            $this->delete($this->input['chat'], $this->input['message_id']);
            $this->input['message_id'] = $this->send($this->input['chat'], '.')['result']['message_id'];
            $this->menu('client', "{$cl}_0");
        }
    }

    public function switchClient($client, $page = 0, ?int $instance = null)
    {
        $clients = $this->readClients($instance);
        if (!empty($clients[$client]['# off'])) {
            unset($clients[$client]['# off']);
        } else {
            $clients[$client]['# off'] = 1;
        }
        unset($clients[$client]['interface']['## time']);
        $this->saveClients($clients, $instance);

        $server = $this->readConfig($instance);
        if (array_key_exists('# PublicKey', $server['peers'][$client])) {
            foreach ($server['peers'][$client] as $k => $v) {
                $new[trim(preg_replace('~#~', '', $k, 1))] = $v;
            }
        } else {
            foreach ($server['peers'][$client] as $k => $v) {
                $new["# $k"] = $v;
            }
        }
        unset($new['## time']);
        unset($new['# ## time']);
        $server['peers'][$client] = $new;
        $this->restartWG($this->createConfig($server, $instance), false, $instance);
    }

    public function resetAmnezia($page = 0)
    {
        $instance = $this->wgInstance();
        $key      = $this->wgKey($instance);
        $ver      = $this->amneziaVer($instance);
        $this->patchPacConf([
            $key . 'amnezia_keys' => null,
            $key . 'presharedkey' => null,
            $key . 'amnezia_ver'  => $ver,
        ]);
        $this->applyAmnezia($ver, $page, false, $instance);
    }

    public function reduceAmnezia($page = 0)
    {
        $map      = ['3.1' => '2', '2' => '1', '1' => '1'];
        $instance = $this->wgInstance();
        $ver      = $this->amneziaVer($instance);
        $this->applyAmnezia($map[$ver] ?? '1', $page, false, $instance);
    }

    public function upgradeAmnezia($page = 0)
    {
        $map      = ['1' => '2', '2' => '3.1', '3.1' => '3.1'];
        $instance = $this->wgInstance();
        $ver      = $this->amneziaVer($instance);
        $this->applyAmnezia($map[$ver] ?? '3.1', $page, false, $instance);
    }

    // диагностика obf-конфига: версии ядра, живые параметры и последняя ошибка awg-quick
    public function amneziaCheck($page = 0)
    {
        $instance = $this->wgInstance();
        $wg       = $this->wgName($instance);
        $out      = [];
        $out[]    = 'tools: ' . (trim($this->dockerExecOut('awg --version', $wg)) ?: 'n/a');
        $out[] = 'go: ' . (trim($this->dockerExecOut('amneziawg-go --version', $wg)) ?: 'n/a');
        $link  = trim($this->dockerExecOut('ip -d link show wg0 2>/dev/null | head -2', $wg));
        if ($link) {
            $out[] = 'link: ' . $link;
        }
        $conf = $this->dockerExecOut('cat /etc/wireguard/wg0.conf', $wg);
        foreach (explode(PHP_EOL, (string) $conf) as $line) {
            if (preg_match('~^\s*(Jc|Jmin|Jmax|S[1-4]|H[1-4]|I[1-5]|HeaderProtectionKey|ContentPaddingAddition|RekeyAfterTime|RekeyTimeout|RejectAfterTime|KeepaliveTimeout|MaxHandshakeAttempts|RandomTrailers|DisableCookies)\s*=\s*\S~', $line)) {
                $out[] = trim($line);
            }
        }
        $hs    = trim($this->dockerExecOut('awg show wg0 latest-handshakes 2>/dev/null', $wg));
        $out[] = 'handshakes: ' . ($hs ?: 'none');
        $show  = trim($this->dockerExecOut('awg show wg0 2>/dev/null | head -40', $wg));
        if ($show) {
            $out[] = 'show: ' . $show;
        }
        $lp = trim($this->dockerExecOut("grep -m1 '^ListenPort' /etc/wireguard/wg0.conf 2>/dev/null", $wg));
        if ($lp) {
            $out[] = 'conf ' . $lp;
        }
        $cl = $this->readClients($instance);
        if (!empty($cl[0]['peers'][0]['Endpoint'])) {
            $out[] = 'client endpoint: ' . $cl[0]['peers'][0]['Endpoint'];
        }
        $resolved = trim($this->dockerExecOut('getent ahosts ' . escapeshellarg(explode(':', $cl[0]['peers'][0]['Endpoint'] ?? '') [0]) . ' 2>/dev/null | awk \'{print $1}\' | sort -u', $wg));
        if ($resolved) {
            $out[] = 'endpoint dns: ' . $resolved;
        }
        $err   = trim($this->dockerExecOut('cat /tmp/wg_last_error 2>/dev/null', $wg));
        if ($err) {
            $out[] = 'last error: ' . $err;
        }
        $this->send($this->input['chat'], '<pre>' . htmlspecialchars(mb_substr(implode(PHP_EOL, $out), 0, 3500)) . '</pre>');
        $this->menu('wg', $page);
    }

    public function switchAmnezia($page = 0)
    {
        $instance = $this->wgInstance();
        $c        = $this->getPacConf();
        $key      = $this->wgKey($instance) . 'amnezia';
        $all      = $this->amneziaAllFields();
        if (!empty($c[$key])) {
            $this->patchPacConf([$key => 0]);
            $clients = $this->readClients($instance);
            foreach ($clients as $k => $v) {
                foreach ($all as $f) {
                    unset($clients[$k]['interface'][$f]);
                }
                unset($clients[$k]['peers'][0]['PresharedKey']);
            }
            $this->saveClients($clients, $instance);

            $wg = $this->readConfig($instance);
            foreach ($all as $f) {
                unset($wg['interface'][$f]);
            }
            foreach (($wg['peers'] ?? []) as $k => $v) {
                unset($wg['peers'][$k]['PresharedKey']);
            }
            $this->restartWG($this->createConfig($wg, $instance), true, $instance);
            $this->menu('wg', $page);
            return;
        }
        $this->applyAmnezia($this->amneziaVer($instance), $page, true, $instance);
    }

    // применяет obf-параметры выбранной версии (1 / 2 / 3.1) к серверу и всем клиентам
    public function applyAmnezia($ver = null, $page = 0, $switch = false, ?int $instance = null)
    {
        $instance = $this->wgInstance($instance);
        $ver      = $ver ?: $this->amneziaVer($instance);
        if ($ver === '3.1' && !$this->awgToolsSupportsAwg3($instance)) {
            $this->answer($this->input['callback_id'], 'wg image is too old for amnezia 3.1, rebuild the image', true);
            $this->menu('wg', $page);
            return;
        }
        $key    = $this->wgKey($instance);
        $fields = $this->amneziaFields($ver);
        $all    = $this->amneziaAllFields();

        // читаем серверный конфиг ДО генерации ключей и записи в pac: иначе при недоступном
        // контейнере в pac останется «amnezia=1», а конфиг будет перезаписан обрывком
        $wg = $this->readConfig($instance);
        if (empty($wg['interface']['PrivateKey'])) {
            $err = 'can not read wg0.conf from ' . $this->wgName($instance);
            $this->dockerExecError($this->wgName($instance), 'applyAmnezia', $err);
            if (!empty($this->input['callback_id'])) {
                $this->answer($this->input['callback_id'], $err, true);
            }
            $this->menu('wg', $page);
            return;
        }
        $ak = $this->amneziaKeys($ver, $instance);
        $this->patchPacConf([
            $key . 'amnezia_ver' => $ver,
            $key . 'amnezia'     => 1,
        ]);

        $pk      = $this->presharedKey($instance);
        $clients = $this->readClients($instance);
        foreach ($clients as $k => $v) {
            foreach ($all as $f) {
                unset($clients[$k]['interface'][$f]);
            }
            unset($clients[$k]['peers'][0]['PresharedKey']);
            $clients[$k]['peers'][0]['PresharedKey'] = $pk;
            foreach ($fields as $f) {
                if (isset($ak[$f]) && $ak[$f] !== '') {
                    $clients[$k]['interface'][$f] = $this->amneziaFieldValue($f, $ak[$f], $ver);
                }
            }
        }
        $this->saveClients($clients, $instance);

        foreach ($all as $f) {
            unset($wg['interface'][$f]);
        }
        foreach ($fields as $f) {
            if (isset($ak[$f]) && $ak[$f] !== '') {
                $wg['interface'][$f] = $this->amneziaFieldValue($f, $ak[$f], $ver);
            }
        }
        foreach (($wg['peers'] ?? []) as $k => $v) {
            $wg['peers'][$k]['PresharedKey'] = $pk;
        }
        $this->restartWG($this->createConfig($wg, $instance), $switch, $instance);
        if (!empty($this->input['callback_id'])) {
            $this->answer($this->input['callback_id'], "amnezia $ver applied, re-import client configs", true);
        }
        $this->menu('wg', $page);
    }

    public function switchTorrent($page = 0, $restart = false)
    {
        $key = $this->wgKey();
        $c   = $this->getPacConf();
        $c[$key . 'blocktorrent'] = empty($c[$key . 'blocktorrent']) ? 1 : 0;
        $this->setPacConf($c);
        $this->iptablesWG();
        $this->answer($this->input['callback_id'], 'доступ к торрентам ' . ($c[$key . 'blocktorrent'] ? 'заблокирован' : 'разблокирован'), true);
        $this->menu('wg', $page);
    }

    public function switchEndpoint($page = 0)
    {
        $key = $this->wgKey() . 'endpoint';
        $c   = $this->getPacConf();
        $this->patchPacConf([$key => empty($c[$key]) ? 1 : 0]);
        $this->menu('wg', $page);
    }

    public function iptablesWG(?int $instance = null)
    {
        $c   = $this->getPacConf();
        $key = $this->wgKey($instance);
        $wg  = $this->wgName($instance);
        $this->dockerExec('iptables -F', $wg);
        if (!empty($c[$key . 'exchange'])) {
            $this->dockerExec('bash /block_exchange.sh', $wg);
        }
        if (!empty($c[$key . 'blocktorrent'])) {
            $this->dockerExec('bash /block_torrent.sh', $wg);
        }
    }
    public function switchExchange($page)
    {
        $key = $this->wgKey();
        $c   = $this->getPacConf();
        $c[$key . 'exchange'] = empty($c[$key . 'exchange']) ? 1 : 0;
        $this->setPacConf($c);
        $this->iptablesWG();
        $this->answer($this->input['callback_id'], 'обмен между пользователями ' . ($c[$key . 'exchange'] ? 'заблокирован' : 'разблокирован'), true);
        $this->menu('wg', $page);
    }

    public function blinkmenuswitch()
    {
        $c = $this->getPacConf();
        $c['blinkmenu'] = $c['blinkmenu'] ? 0 : 1;
        $this->setPacConf($c);
        $this->menu('config');
    }

    public function sendQr($name, $code, $title = false)
    {
        $qr      = preg_replace(['~\s+~', '~\(~', '~\)~'], ['_'], $name);
        $qr_file = __DIR__ . "/qr/$qr.png";
        exec("qrencode -t png -o $qr_file '$code'");
        $r = $this->sendPhoto(
            $this->input['chat'],
            curl_file_create($qr_file),
            $title ?: $name
        );
        unlink($qr_file);
    }

    public function qrPeer($client)
    {
        $cl      = $client;
        $client  = $this->readClients()[$client];
        $name    = $this->getName($client['interface']);
        if ($this->getWGType() == 'awg') {
            $this->sendQr($name, preg_replace('/^vpn:\/\//', '', $this->getAmneziaShortLink($client)), "$name for AmneziaVPN");
            $this->sendQr($name, $this->createConfig($client), "$name for AmneziaWG");
        } else {
            $this->sendQr($name, $this->createConfig($client), "$name for Wireguard");
        }
        if ($this->getPacConf()['blinkmenu']) {
            $this->delete($this->input['chat'], $this->input['message_id']);
            $this->input['message_id'] = $this->send($this->input['chat'], '.')['result']['message_id'];
            $this->menu('client', "{$cl}_0");
        }
    }

    public function qrSS()
    {
        $conf    = $this->getPacConf();
        $ip      = $this->ip;
        $domain  = $this->getDomain();
        $scheme  = empty($ssl = $this->nginxGetTypeCert()) ? 'http' : 'https';
        $ss      = $this->getSSConfig();
        $p       = $this->getPorts();
        $port    = !empty($ss['plugin']) ? (!empty($ssl) ? 443 : 80) : $p['ss']['port'];
        $ss_link = preg_replace('~==~', '', 'ss://' . base64_encode("{$ss['method']}:{$ss['password']}")) . "@$domain:$port" . (!empty($ss['plugin']) ? '?plugin=' . urlencode("v2ray-plugin;path=/v2ray;host=$domain" . (!empty($ssl) ? ';tls' : '')) : '');
        $qr_file = __DIR__ . "/qr/shadowsocks.png";
        exec("qrencode -t png -o $qr_file '$ss_link'");
        $r = $this->sendPhoto(
            $this->input['chat'],
            curl_file_create($qr_file),
            "<code>$ss_link</code>"
        );
        unlink($qr_file);
        if ($this->getPacConf()['blinkmenu']) {
            $this->delete($this->input['chat'], $this->input['message_id']);
            $this->input['message_id'] = $this->send($this->input['chat'], '.')['result']['message_id'];
            $this->menu('ss');
        }
    }

    public function qrXray($i, $s = false)
    {
        $link    = $this->linkXray($i, $s);
        $qr_file = __DIR__ . "/qr/xray.png";
        exec("qrencode -t png -o $qr_file '$link'");
        $r = $this->sendPhoto(
            $this->input['chat'],
            curl_file_create($qr_file),
            "<code>$link</code>"
        );
        unlink($qr_file);
        if ($this->getPacConf()['blinkmenu']) {
            $this->delete($this->input['chat'], $this->input['message_id']);
            $this->input['message_id'] = $this->send($this->input['chat'], '.')['result']['message_id'];
            $this->xray();
        }
    }

    public function qrMtproto()
    {
        $link    = $this->linkMtproto();
        $qr_file = __DIR__ . "/qr/mtproto.png";
        exec("qrencode -t png -o $qr_file '$link'");
        $r = $this->sendPhoto(
            $this->input['chat'],
            curl_file_create($qr_file),
            "<code>$link</code>"
        );
        unlink($qr_file);
        if ($this->getPacConf()['blinkmenu']) {
            $this->delete($this->input['chat'], $this->input['message_id']);
            $this->input['message_id'] = $this->send($this->input['chat'], '.')['result']['message_id'];
            $this->mtproto();
        }
    }

    public function upload($name, $code, $chat = false)
    {
        // /logs больше не общий том контейнеров: временный файл кладём в /tmp
        $path = "/tmp/$name";
        file_put_contents($path, $code);
        $r = $this->sendFile(
            $chat ?: $this->input['chat'],
            curl_file_create($path),
        );
        unlink($path);
        return $r;
    }

    public function proxy()
    {
        $proxy = trim($this->dockerExecOut("getent hosts proxy | awk '{ print $1 }'"));
        $this->createPeer("$proxy/32", 'proxy');
    }

    public function addSubnets($page = 0)
    {
        $this->createPeer(implode(',', $this->getPacConf()['subnets']), 'list');
    }

    public function change_server_ip($ip)
    {
        $conf = $this->readConfig();
        $conf['interface']['Address'] = $ip;
        $this->restartWG($this->createConfig($conf));
    }

    public function reply()
    {
        if (!empty($_SESSION['reply'][$this->input['reply']])) {
            $this->delete($this->input['chat'], $this->input['reply']);
            $this->delete($this->input['chat'], $this->input['message_id']);
            $callback = $_SESSION['reply'][$this->input['reply']]['callback'];
            $this->input['message_id'] = $this->input['callback_id'] = $_SESSION['reply'][$this->input['reply']]['start_message'];
            $this->{$callback}($this->input['message'], ...$_SESSION['reply'][$this->input['reply']]['args']);
            $this->answer($_SESSION['reply'][$this->input['reply']]['start_message']);
            unset($_SESSION['reply'][$this->input['reply']]);
        }
    }

    public function addNipdomain()
    {
        $this->addDomain(str_replace('.', '-', $this->ip) . '.nip.io');
    }

    public function addDomain($domain, $nomenu = false)
    {
        $domain = trim($domain);
        if (!empty($domain)) {
            $conf = $this->getPacConf();
            $conf['domain'] = idn_to_ascii($domain);
            $this->setPacConf($conf);
            $this->chocdomain($domain);
            $this->setUpstreamDomainOcserv($domain);
            $this->setUpstreamDomainNaive($domain);
            $this->cloakNginx();
        }
        if (empty($nomenu)) {
            sleep(3);
            $this->menu('config');
        }
    }

    public function sslip()
    {
        require __DIR__ . '/config.php';
        $p  = $this->getPacConf();
        $ip = getenv('IP');
        // виджет нагрузки уходит первым: сообщение "start IP" ниже станет меню, и виджет
        // окажется над ним (в самом меню блока метрик больше нет). force: рестарт — явное действие
        $this->sendMetricsWidget(true);
        $r  = $this->send($c['admin'][0], "start $ip");

        $this->input['chat']        = $c['admin'][0];
        $this->input['message_id']  = $r['result']['message_id'];
        $this->input['callback_id'] = false;
        if (empty($p)) {
            $this->addDomain(str_replace('.', '-', $this->ip) . '.nip.io', 1);
            $this->setSSL('letsencrypt');
        }
        $this->menu();
    }

    public function comment($text, $tag)
    {
        $text = explode("\n", $text);
        foreach ($text as $k => $v) {
            if (preg_match("~##$tag~", $v)) {
                $text[$k] = "#-$tag";
                continue;
            }
            $text[$k] = "#$v";
        }
        return implode("\n", $text);
    }

    public function uncomment($text, $tag)
    {
        $text = explode("\n", $text);
        foreach ($text as $k => $v) {
            if (preg_match("~#-$tag~", $v)) {
                $text[$k] = "##$tag";
                continue;
            }
            $text[$k] = preg_replace('~#~', '', $v, 1);
        }
        return implode("\n", $text);
    }

    public function deleteSSL($notmenu = false)
    {
        unlink('/certs/cert_private');
        unlink('/certs/cert_public');
        $conf = $this->getPacConf();
        unset($conf['letsencrypt']);
        $this->setPacConf($conf);
        $this->adguardSync();
        $this->cloakNginx();
        if (!$notmenu) {
            $this->menu('config');
        }
    }

    public function updateUnitInitConfig()
    {
        $unit = $this->controlUnit('config');
        file_put_contents('/config/unit.json', $unit);
    }

    public function setSSL($name)
    {
        $conf = $this->getPacConf();
        switch ($name) {
            case 'letsencrypt':
                $out[] = 'Install certificate:';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $adguardClient = $conf['adguardkey'] ? "-d {$conf['adguardkey']}.{$conf['domain']}" : '';
                $oc = $this->getHashSubdomain('oc');
                $np = $this->getHashSubdomain('np');
                exec("certbot certonly --force-renew --preferred-chain 'ISRG Root X1' -n --agree-tos --email mail@{$conf['domain']} -d {$conf['domain']}" . ($oc ? " -d $oc.{$conf['domain']}" : '') . ($np ? " -d $np.{$conf['domain']}" : '') . " $adguardClient --webroot -w /certs/ --logs-dir /tmp --max-log-backups 0 2>&1", $out, $code);
                if ($code > 0) {
                    $this->send($this->input['chat'], "ERROR\n" . implode("\n", $out));
                    break;
                }
                $out[] = 'Generate bundle';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $bundle = file_get_contents("/etc/letsencrypt/live/{$conf['domain']}/privkey.pem") . file_get_contents("/etc/letsencrypt/live/{$conf['domain']}/fullchain.pem");
                $conf['letsencrypt'] = 'letsencrypt';
                break;
            case 'self':
                $r      = $this->request('getFile', ['file_id' => $this->input['file_id']]);
                $bundle = file_get_contents($this->file . $r['result']['file_path']);
                $conf['letsencrypt'] = 'self';
                break;
        }
        if (preg_match('~[^\s]+BEGIN PRIVATE KEY.+?END PRIVATE KEY[^\s]+~s', $bundle, $m)) {
            $this->setPacConf($conf);
            file_put_contents('/certs/cert_private', $m[0]);
            file_put_contents('/certs/cert_public', preg_replace('~[^\s]+BEGIN PRIVATE KEY.+?END PRIVATE KEY[^\s]+~s', '', $bundle));
            $this->adguardSync();
            $this->cloakNginx();
        } else {
            $this->update($this->input['chat'], $this->input['message_id'], "wrong format key");
        }
        sleep(3);
        $this->menu('config');
    }

    public function controlUnit($url, $method = 'GET', $json = false, $bundle = false)
    {
        $ch = curl_init();
        $opt = [
            CURLOPT_CUSTOMREQUEST    => $method,
            CURLOPT_URL              => "http://localhost/$url",
            CURLOPT_RETURNTRANSFER   => 1,
            CURLOPT_UNIX_SOCKET_PATH => '/var/run/control.unit.sock',
            CURLOPT_TIMEOUT          => 10,
        ];
        if ($json) {
            $opt[CURLOPT_POSTFIELDS] = $json;
        }
        if ($bundle) {
            $opt[CURLOPT_POSTFIELDS] = ['file' => new CURLStringFile($bundle, 'bundle.pem', 'text/plain')];
        }
        curl_setopt_array($ch, $opt);
        $r = curl_exec($ch);
        return $r ?: 'lost connect to unit';
    }

    public function delDomain()
    {
        $this->deleteSSL(1);
        $conf = $this->getPacConf();
        unset($conf['domain']);
        $this->setPacConf($conf);
        $this->setUpstreamDomainOcserv('');
        $this->chocdomain('');
        $this->adguardSync();
        $this->cloakNginx();
        $this->menu('config');
    }

    public function addips()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} list subnets separated by commas",
            $this->input['message_id'],
            reply: 'list subnets separated by commas',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'createPeer',
            'args'          => ['subnet'],
        ];
    }

    // чтение под разделяемой блокировкой: не отдаём наружу частично записанный файл
    public function getPacConf(): array
    {
        $f = @fopen($this->pac, 'r');
        if (!$f) {
            return [];
        }
        $locked = flock($f, LOCK_SH);
        $decoded = json_decode((string) stream_get_contents($f), true);
        if ($locked) {
            flock($f, LOCK_UN);
        }
        fclose($f);
        return is_array($decoded) ? $decoded : [];
    }

    // запись в тот же inode (pac.json примонтирован в wg-контейнеры файлом, поэтому rename нельзя)
    public function setPacConf(array $conf)
    {
        $json = json_encode($conf, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }
        $f = @fopen($this->pac, 'c+');
        if (!$f) {
            return false;
        }
        $locked = flock($f, LOCK_EX);
        ftruncate($f, 0);
        rewind($f);
        $len = fwrite($f, $json);
        fflush($f);
        if ($locked) {
            flock($f, LOCK_UN);
        }
        fclose($f);
        return $len === strlen($json);
    }

    // точечное обновление под блокировкой: не перетирает ключи, которые успели изменить
    // между getPacConf() и setPacConf() (cron и бот пишут один и тот же файл)
    public function patchPacConf(array $patch): bool
    {
        $f = @fopen($this->pac, 'c+');
        if (!$f) {
            return false;
        }
        $locked = flock($f, LOCK_EX);
        $conf = json_decode((string) stream_get_contents($f), true);
        $conf = is_array($conf) ? $conf : [];
        foreach ($patch as $k => $v) {
            if ($v === null) {
                unset($conf[$k]);
            } else {
                $conf[$k] = $v;
            }
        }
        $json = json_encode($conf, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ok   = false;
        if ($json !== false) {
            ftruncate($f, 0);
            rewind($f);
            $ok = fwrite($f, $json) === strlen($json);
            fflush($f);
        }
        if ($locked) {
            flock($f, LOCK_UN);
        }
        fclose($f);
        return $ok;
    }

    public function domain()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter domain",
            $this->input['message_id'],
            reply: 'enter domain',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'addDomain',
            'args'          => [],
        ];
    }

    public function selfssl()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send file with your certificate chain and private key <code>cat key.pem ca.pem cert.pem</code>",
            $this->input['message_id'],
            reply: 'send file with your certificate chain and private key',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'selfsslInstall',
            'args'          => [],
        ];
    }

    public function adguardSync()
    {
        $pac = $this->getPacConf();
        $pac['adpswd'] = $pac['adpswd'] ?: substr(hash('md5', time()), 0, 10);
        $this->setPacConf($pac);
        $ssl = $this->nginxGetTypeCert();
        $c   = yaml_parse_file($this->adguard);
        $this->stopAd();
        $c['users'][0]['password'] = password_hash($pac['adpswd'], PASSWORD_DEFAULT);
        if (!empty($ssl) && !empty($pac['domain']) && empty($c['tls']['enabled'])) {
            $c['tls']['enabled']     = true;
            $c['tls']['server_name'] = $pac['domain'];
        }
        yaml_emit_file($this->adguard, $c);
        $this->startAd();
    }

    public function adguardpsswd()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter password",
            $this->input['message_id'],
            reply: 'enter password',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'chpsswd',
            'args'          => [],
        ];
    }

    public function setAdguardKey()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter key",
            $this->input['message_id'],
            reply: 'enter key',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setAdKey',
            'args'          => [],
        ];
    }

    public function timerXr($k)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter time like https://www.php.net/manual/ru/function.strtotime.php:",
            $this->input['message_id'],
            reply: 'enter time like https://www.php.net/manual/ru/function.strtotime.php:',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setTimerXr',
            'args'          => [$k],
        ];
    }

    public function setAdKey($key)
    {
        $c = $this->getPacConf();
        $c['adguardkey'] = $key;
        $this->setPacConf($c);
        $this->menu('adguard');
    }

    public function enterAdmin()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter id",
            $this->input['message_id'],
            reply: 'enter id',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'addAdmin',
            'args'          => [],
        ];
    }

    public function addSubdomain()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter subdomain",
            $this->input['message_id'],
            reply: 'enter subdomain',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setSubdomain',
            'args'          => [],
        ];
    }

    public function setIpLimit()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter seconds and count ip",
            $this->input['message_id'],
            reply: 'enter seconds:count_ip',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'switchIpLimit',
            'args'          => [],
        ];
    }

    public function changePort($container)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} number port",
            $this->input['message_id'],
            reply: 'number port',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setPort',
            'args'          => [$container],
        ];
    }

    public function addLinkDomain()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter domain for link",
            $this->input['message_id'],
            reply: 'enter domain for link',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setLinkDomain',
            'args'          => [],
        ];
    }

    public function setLinkDomain($text)
    {
        $c = $this->getPacConf();
        if (empty($text)) {
            unset($c['linkdomain']);
        } else {
            $c['linkdomain'] = trim($text);
        }
        $this->setPacConf($c);
        $this->xray();
    }

    public function setSubdomain($text)
    {
        $c = $this->getPacConf();
        if (empty($text)) {
            unset($c['subdomain']);
        } else {
            $c['subdomain'] = array_filter(explode(',', $text), fn($e) => !empty(trim($e)));
        }
        $this->setPacConf($c);
        $this->menu('config');
    }

    public function enterPage()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter limit on page",
            $this->input['message_id'],
            reply: 'enter limit on page',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setPage',
            'args'          => [],
        ];
    }

    public function setPage($text)
    {
        // применяем сразу: меню настроек рисуется после записи, а лимит хранится в объекте
        $limit = max(1, min(25, (int) $text ?: 5));
        $c = $this->getPacConf();
        $c['limitpage'] = $limit;
        $this->setPacConf($c);
        $this->limit = $limit;
        $this->menu('config');
    }

    public function addAdmin($id)
    {
        $file = __DIR__ . '/config.php';
        require $file;
        $c['admin'][] = $id;
        file_put_contents($file, "<?php\n\n\$c = " . var_export($c, true) . ";\n");
        $this->menu('config');
    }

    public function delAdmin($id)
    {
        $file = __DIR__ . '/config.php';
        require $file;
        unset($c['admin'][array_search($id, $c['admin'])]);
        file_put_contents($file, "<?php\n\n\$c = " . var_export($c, true) . ";\n");
        $this->menu('config');
    }

    public function chpsswd($pass)
    {
        $out[] = 'Restart Adguard Home';
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
        $out[] = $this->stopAd();
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
        $c = yaml_parse_file($this->adguard);
        $c['users'][0]['password'] = password_hash($pass, PASSWORD_DEFAULT);
        yaml_emit_file($this->adguard, $c);
        $p = $this->getPacConf();
        $p['adpswd'] = $pass;
        $this->setPacConf($p);
        $out[] = $this->startAd();
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
        sleep(3);
        $this->menu('adguard');
    }

    public function adguardreset()
    {
        $out[] = 'Restart Adguard Home';
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
        exec('git -C / checkout config/AdGuardHome.yaml');
        $this->adguardSync();
        $this->cloakNginx();
        sleep(3);
        $this->menu('adguard');
    }

    public function guidv4($data = null) {
        // Generate 16 bytes (128 bits) of random data or use the data passed into the function.
        $data = $data ?? random_bytes(16);
        assert(strlen($data) == 16);

        // Set version to 0100
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        // Set bits 6-7 to 10
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        // Output the 36 character UUID.
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    public function adguardXrayClients()
    {
        $xr = $this->getXray();
        $ad = yaml_parse_file($this->adguard);
        foreach ($xr['inbounds'][0]['settings']['clients'] as $k => $v) {
            $tmp[] = [
                'safe_search' => [
                    'enabled'    => true,
                    'bing'       => true,
                    'duckduckgo' => true,
                    'google'     => true,
                    'pixabay'    => true,
                    'yandex'     => true,
                    'youtube'    => true,
                ],
                'blocked_services' => [
                    'schedule' => ['time_zone' => date_default_timezone_get()],
                    'ids'      => [],
                ],
                'name'                        => $v['email'],
                'ids'                         => [$v['id']],
                'tags'                        => [],
                'upstreams'                   => [],
                'uid'                         => $v['id'],
                'upstreams_cache_size'        => 0,
                'upstreams_cache_enabled'     => false,
                'use_global_settings'         => true,
                'filtering_enabled'           => false,
                'parental_enabled'            => false,
                'safebrowsing_enabled'        => false,
                'use_global_blocked_services' => true,
                'ignore_querylog'             => false,
                'ignore_statistics'           => false,
            ];
        }
        $ad['clients']['persistent'] = $tmp;
        yaml_emit_file($this->adguard, $ad);
        $this->stopAd();
        $this->startAd();
    }

    public function checkdns()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter dns address
Plain DNS:
<code>example.org 94.140.14.14</code>
DNS-over-TLS:
<code>example.org tls://dns.adguard.com</code>
DNS-over-TLS with IP:
<code>example.org tls://dns.adguard.com 94.140.14.14</code>
DNS-over-HTTPS with HTTP/2:
<code>example.org https://dns.adguard.com/dns-query</code>
DNS-over-HTTPS forcing HTTP/3 only:
<code>example.org h3://dns.google/dns-query</code>
DNS-over-HTTPS with IP:
<code>example.org https://dns.adguard.com/dns-query 94.140.14.14</code>",
            $this->input['message_id'],
            reply: 'enter command',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'dnscheck',
            'args'          => [],
        ];
    }

    public function dnscheck($dns)
    {
        exec("JSON=1 dnslookup $dns", $out, $code);
        if ($code) {
            $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out), mode: false);
        } else {
            $this->send($this->input['chat'], "JSON=1 dnslookup $dns\n" . implode("\n", $out), mode: false);
        }
        sleep(3);
        $this->menu('adguard');
    }

    public function addupstream()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter address upstream",
            $this->input['message_id'],
            reply: 'enter address upstream',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'upstream',
            'args'          => [],
        ];
    }

    public function upstream($url)
    {
        $out[] = 'Restart Adguard Home';
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
        $out[] = $this->stopAd();
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
        $c = yaml_parse_file($this->adguard);
        $c['dns']['upstream_dns'][] = $url;
        yaml_emit_file($this->adguard, $c);
        $out[] = $this->startAd();
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
        sleep(3);
        $this->menu('adguard');
    }

    public function delupstream($k)
    {
        $out[] = 'Restart Adguard Home';
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
        $this->stopAd();
        $c = yaml_parse_file($this->adguard);
        unset($c['dns']['upstream_dns'][$k]);
        $c['dns']['upstream_dns'] = array_values($c['dns']['upstream_dns']);
        yaml_emit_file($this->adguard, $c);
        $this->startAd();
        $this->menu('adguard');
    }

    public function startAd()
    {
        return $this->dockerExecOut('/opt/adguardhome/AdGuardHome --no-check-update --pidfile /opt/adguardhome/pid -c /config/AdGuardHome.yaml -h 0.0.0.0 -w /opt/adguardhome/work', 'ad', false);
    }

    public function stopAd()
    {
        return $this->dockerExecOut('kill -15 $(cat /opt/adguardhome/pid)', 'ad');
    }

    public function selfsslInstall()
    {
        $this->setSSL('self');
    }

    public function include($type)
    {
        switch ($type) {
            case 'rulessetlist':
                $r = $this->send(
                    $this->input['chat'],
                    "@{$this->input['username']} outbound[:behavior]:time:URL (time: 60s, 30m, 12h, 1d)",
                    $this->input['message_id'],
                    reply: 'outbound[:behavior]:time:URL (60s, 30m, 12h, 1d)',
                );
                break;
            case 'externaloutbounds':
                $r = $this->send(
                    $this->input['chat'],
                    "@{$this->input['username']} " . $this->i18n('enter external outbound'),
                    $this->input['message_id'],
                    reply: $this->i18n('enter external outbound'),
                );
                break;

            default:
                $r = $this->send(
                    $this->input['chat'],
                    "@{$this->input['username']} list separated by commas",
                    $this->input['message_id'],
                    reply: 'list separated by commas',
                );
                break;
        }
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'addInclude',
            'args'          => [$type],
        ];
    }

    public function addInclude(string $domains, $type)
    {
        if ($type == 'rulessetlist') {
            // проверяем каждый пункт парсером: time может быть 60, 60s, 30m, 12h, 1d
            foreach (array_filter(array_map('trim', explode(',', $domains))) as $line) {
                if (empty($this->parseRuleSetKey($line))) {
                    $this->send($this->input['from'], 'wrong pattern, enter outbound[:behavior]:time:URL (time: 60s, 30m, 12h, 1d)');
                    return;
                }
            }
        }
        if ($type == 'externaloutbounds') {
            $domains = $this->parseExternalOutbounds($domains);
            if (empty($domains)) {
                $this->send(
                    $this->input['chat'],
                    "@{$this->input['username']} " . $this->i18n('invalid outbound link'),
                    $this->input['message_id'],
                );
                $this->xtlsexternal();
                return;
            }
        } else {
            $domains = explode(',', $domains);
            $domains = array_filter($domains, fn($x) => !empty(trim($x)));
        }
        if (!empty($domains)) {
            $conf = $this->getPacConf();
            foreach ($domains as $k => $v) {
                if (in_array($type, ['white', 'deny'])) {
                    $conf[$type][] = $v;
                } else {
                    $conf[$type][in_array($type, ['rulessetlist', 'packagelist', 'processlist', 'externaloutbounds']) ? trim($v) : idn_to_ascii(trim($v))] = true;
                }
            }
            ksort($conf[$type]);
            $this->setPacConf($conf);
            // искали по фразе — сбрасываем фильтр, иначе новый пункт может не попасть на экран
            $this->listFilterSet((string) $type, '');
            $page = (int) floor(array_search($v, array_keys($conf[$type])) / $this->limit);
        }
        $page = $page ?: -2;
        $this->backXtlsList($type, $page);
    }

    // одна vless-ссылка может содержать запятые (alpn=h2,http/1.1), поэтому сначала
    // пытаемся принять весь текст как одну ссылку, и только потом режем на список
    public function parseExternalOutbounds(string $text): array
    {
        $text = trim($text);
        // полный конфиг (.conf / json) принимаем целиком и конвертим в ссылку
        if (!empty($link = $this->normalizeOutbound($text))) {
            return [$link];
        }
        $list = [];
        foreach (preg_split('~[\s,]+~', $text) as $v) {
            $v = trim($v);
            if (!empty($v) && !empty($link = $this->normalizeOutbound($v))) {
                $list[] = $link;
            }
        }
        return $list;
    }

    // ── поиск по спискам (по вхождению фразы) ───────────────────────────────────
    // Фраза живёт в сессии пользователя и применяется ДО постраничности. Индексы в
    // callback'ах (/change<type> N, /hostsDelete N) считаются по отфильтрованному
    // списку, поэтому фильтр применяется и там, где по индексу ищется элемент.

    protected function listFilter(string $type): string
    {
        return trim((string) ($_SESSION['listSearch'][$type] ?? ''));
    }

    protected function listFilterSet(string $type, $text): void
    {
        if (!isset($_SESSION['listSearch']) || !is_array($_SESSION['listSearch'])) {
            $_SESSION['listSearch'] = [];
        }
        $text = trim((string) $text);
        if ($text === '') {
            unset($_SESSION['listSearch'][$type]);
        } else {
            $_SESSION['listSearch'][$type] = $text;
        }
    }

    // оставляем элементы, у которых фраза встречается в ключе и/или значении (без учёта регистра)
    protected function listFilterApply(array $list, string $filter = '', bool $byKey = true, bool $byValue = false): array
    {
        if ($filter === '') {
            return $list;
        }
        $out = [];
        foreach ($list as $k => $v) {
            $hit = ($byKey && mb_stripos((string) $k, $filter) !== false)
                || ($byValue && is_scalar($v) && mb_stripos((string) $v, $filter) !== false);
            if ($hit) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    // кнопки поиска: 🔍 <фраза> (найдено) и ✖ сброс
    protected function listSearchRow(string $type, int $found): array
    {
        $filter = $this->listFilter($type);
        $row    = [[
            'text'          => $filter === ''
                ? '🔍 ' . $this->i18n('search')
                : '🔍 ' . htmlspecialchars($filter, ENT_QUOTES, 'UTF-8') . ' (' . $found . ')',
            'callback_data' => "/listSearch $type",
        ]];
        if ($filter !== '') {
            $row[] = [
                'text'          => '✖ ' . $this->i18n('reset'),
                'callback_data' => "/listSearchDel $type",
            ];
        }
        return $row;
    }

    // поиск в списке: спрашиваем фразу через reply и запоминаем её в сессии
    public function listSearch($type)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} " . $this->i18n('enter search phrase'),
            $this->input['message_id'],
            reply: $this->i18n('enter search phrase'),
        );
        if (!empty($r['result']['message_id'])) {
            $_SESSION['reply'][$r['result']['message_id']] = [
                'start_message' => $this->input['message_id'],
                'callback'      => 'listSearchDo',
                'args'          => [$type],
            ];
        }
    }

    public function listSearchDo($text, $type)
    {
        $this->listFilterSet((string) $type, (string) $text);
        $this->listScreen((string) $type, 0);
    }

    public function listSearchDel($type)
    {
        $this->listFilterSet((string) $type, '');
        $this->listScreen((string) $type, 0);
    }

    // перерисовка экрана списка без побочных эффектов: backXtlsList дёргает pacUpdate,
    // xrayUpdateRules и syncDeny — для поиска (только чтение) это лишнее
    protected function listScreen($type, $page = 0)
    {
        switch ($type) {
            case 'hosts':
                $this->xtlshosts($page);
                break;
            case 'white':
                $this->denyList($page, 1);
                break;
            case 'deny':
                $this->denyList($page, 0);
                break;
            case 'tunpackage':
                $this->tunpackage($page);
                break;
            case 'tunprocess':
                $this->tunprocess($page);
                break;
            case 'blocklist':
                $this->xtlsblock($page);
                break;
            case 'warplist':
                $this->xtlswarp($page);
                break;
            case 'packagelist':
                $this->xtlsapp($page);
                break;
            case 'processlist':
                $this->xtlsprocess($page);
                break;
            case 'subnetlist':
                $this->xtlssubnet($page);
                break;
            case 'rulessetlist':
                $this->xtlsrulesset($page);
                break;
            case 'externaloutbounds':
                $this->xtlsexternal($page);
                break;
            case 'includelist':
                // этот список показывают два экрана (pacMenu и proxy list) — возвращаем туда, откуда искали
                if (!empty($_SESSION['proxylistentry'])) {
                    $this->xtlsproxy($page);
                } else {
                    $this->pacMenu($page);
                }
                break;
        }
    }

    public function backXtlsList($type, $page = 0)
    {
        switch ($type) {
            case 'includelist':
                $this->pacUpdate($_SESSION['proxylistentry']);
                if (!empty($_SESSION['proxylistentry'])) {
                    $this->xtlsproxy($page);
                }
                break;
            case 'blocklist':
                $this->xrayUpdateRules();
                $this->xtlsblock($page);
                break;
            case 'warplist':
                $this->xrayUpdateRules();
                $this->xtlswarp($page);
                break;
            case 'processlist':
                $this->xtlsprocess($page);
                break;
            case 'packagelist':
                $this->xtlsapp($page);
                break;
            case 'subnetlist':
                $this->xtlssubnet($page);
                break;
            case 'externaloutbounds':
                $this->xrayUpdateRules();
                $this->xtlsexternal($page);
                break;
            case 'rulessetlist':
                $this->xtlsrulesset($page);
                break;
            case 'hosts':
                $this->xtlshosts($page);
                break;
            case 'tunprocess':
                $this->tunprocess($page);
                break;
            case 'tunpackage':
                $this->tunpackage($page);
                break;
            case 'white':
            case 'deny':
                $this->syncDeny();
                $this->denyList($page, $type == 'white' ? 1 : 0);
                break;
        }
    }

    // маршрут серверного ядра: warp | <ссылка на профиль> | rules | none
    // all to warp / all to external outbound / только warplist / ничего (всё напрямую)
    protected function xrRoute(): string
    {
        $p = $this->getPacConf();
        $r = (string) ($p['xrroute'] ?? '');
        if (in_array($r, ['warp', 'rules', 'none'], true)) {
            return $r;
        }
        if ($r !== '' && !empty($this->parseNode($r))) {
            return $r;
        }
        // миграция со старых ключей (xrexit/xrwarp + xrfinal)
        foreach (['xrexit', 'xrwarp'] as $key) {
            $mode = (string) ($p[$key] ?? '');
            if (in_array($mode, ['off', 'rules', 'on'], true)) {
                if ($mode === 'rules') {
                    return 'rules';
                }
                if ($mode === 'off') {
                    return 'none';
                }
                $old = (string) ($p['xrfinal'] ?? '');
                return ($old !== '' && $old !== 'warp') ? $old : 'warp';
            }
        }
        if ((string) ($p['xrfinal'] ?? '') === 'warp') {
            return 'warp';
        }
        return !empty(array_filter((array) ($p['warplist'] ?? []))) ? 'rules' : 'none';
    }

    // цикл: all to warp -> каждый внешний профиль -> rules -> none -> ...
    protected function xrRouteNext(): string
    {
        $cur = $this->xrRoute();
        $ext = $this->extProfiles($this->getPacConf());
        if ($cur === 'warp') {
            return $ext[0] ?? 'rules';
        }
        if ($cur === 'none') {
            return 'warp';
        }
        if ($cur === 'rules') {
            return 'none';
        }
        $i = array_search($cur, $ext, true);
        return $i === false ? 'rules' : ($ext[$i + 1] ?? 'rules');
    }

    public function xrRouteName(string $route): string
    {
        if ($route === 'none') {
            return $this->i18n('none');
        }
        if ($route === 'rules') {
            return $this->i18n('rules');
        }
        if ($route === '' || $route === 'warp') {
            return $this->i18n('all to warp');
        }
        return $this->i18n('all to') . ' ' . $this->listTargetName($route);
    }

    // server routes: выкл -> warp -> внешние узлы (id) -> выкл
    public function nextWarpTarget($value, array $ids)
    {
        if (empty($value) || $value === 'default') {
            return 'warp';
        }
        if (true === $value || 'warp' === $value) {
            return $ids[0] ?? false;
        }
        // старый формат (вся ссылка) приводим к id: иначе первое нажатие сбрасывало пункт в off
        if (is_string($value) && !str_starts_with($value, 'ext:') && str_contains($value, '://')) {
            $value = $this->extId($value);
        }
        $i = array_search($value, $ids, true);
        return $i === false ? false : ($ids[$i + 1] ?? false);
    }

    // подпись статуса пункта server routes
    public function warpTargetName($value, ?array $byId = null): string
    {
        if (empty($value) || $value === 'default') {
            return $this->i18n('off');
        }
        if (true === $value || 'warp' === $value) {
            return $this->i18n('via') . ' ' . $this->i18n('warp');
        }
        return $this->i18n('via') . ' ' . $this->listTargetName((string) $value, $byId);
    }

    // делит значения списка на домены и подсети
    protected function splitRoutes(array $values): array
    {
        $domains = [];
        $ips     = [];
        foreach ($values as $value) {
            if (preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', (string) $value)) {
                $ips[] = (string) $value;
            } else {
                $domains[] = (string) $value;
            }
        }
        return [$domains, $ips];
    }

    public function xrayUpdateRules()
    {
        $c  = $this->getPacConf();
        $xr = $this->getXray();
        $route = $this->xrRoute();
        $xr['outbounds'] = [
            [
                "protocol" => "freedom",
                "tag"      => "direct",
                // Xray >= 26.5 блокирует у Freedom приватные и зарезервированные IP,
                // если трафик пришёл из VLESS/VMess/Trojan-входящего («target blocked
                // by a finalrule»): клиентские socks-обёртки (WARP+ на wp, dns на ad)
                // переставали доходить до внутренних контейнеров. Правило allow
                // открывает только внутреннюю docker-сеть 10.10.0.0/24 + 10.10.1.0/24,
                // остальное (в т.ч. 127.0.0.0/8, 169.254.0.0/16) остаётся закрытым.
                "settings" => [
                    "finalRules" => [
                        [
                            "action" => "allow",
                            "ip"     => ["10.10.0.0/23"],
                        ],
                    ],
                ],
            ],
            [
                "protocol" => "blackhole",
                "tag"      => "block",
            ],
        ];
        // WARP — встроенный outbound серверного ядра (socks в контейнер wp/microsocks)
        $xr['outbounds'][] = [
            "protocol" => "socks",
            "tag"      => "warp",
            "settings" => [
                'servers' => [
                    [
                        "address" => "10.10.0.13",
                        "port"    => 1080,
                    ],
                ],
            ],
        ];
        // внешние профили — такие же outbound'ы серверного ядра, как у клиентов
        $ext = [];
        foreach ($this->extProfiles($c) as $i => $link) {
            $node = (array) $this->parseNode($link);
            if (empty($node)) {
                continue;
            }
            $out = $this->hopOutbound($node, 'v2ray', 'ext' . ($i + 1));
            if (!empty($out['settings'])) {
                $xr['outbounds'][] = $out;
                // ключи карты: и ссылка (server routing хранит её), и id (списки хранят его)
                $ext[$link]              = (string) $out['tag'];
                $ext[$this->extId($link)] = (string) $out['tag'];
            }
        }
        // тег маршрута: warp или конкретный профиль (для rules/none пусто)
        $tag   = $route === 'warp' ? 'warp' : ($ext[$route] ?? '');
        $rules = [];
        if (!empty($c['blocklist']) && !empty(array_filter($c['blocklist']))) {
            $domains = array_keys(array_filter($c['blocklist'], function ($v, $k){
                    if (!empty($v)) {
                        if (!preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', $k)) {
                            return true;
                        }
                    }
                    return false;
                }, ARRAY_FILTER_USE_BOTH));
            if (!empty($domains)) {
                $rules[] = [
                    "type"        => "field",
                    "outboundTag" => "block",
                    "domain"      => array_keys(array_filter($c['blocklist'], function ($v, $k){
                        if (!empty($v)) {
                            if (!preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', $k)) {
                                return true;
                            }
                        }
                        return false;
                    }, ARRAY_FILTER_USE_BOTH)),
                ];
            }
        }
        if (!empty($c['blocklist']) && !empty(array_filter($c['blocklist']))) {
            $ips = array_keys(array_filter($c['blocklist'], function ($v, $k){
                    if (!empty($v)) {
                        if (preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', $k)) {
                            return true;
                        }
                    }
                    return false;
                }, ARRAY_FILTER_USE_BOTH));
            if (!empty($ips)) {
                $rules[] = [
                    "type"        => "field",
                    "outboundTag" => "block",
                    "ip"          => array_keys(array_filter($c['blocklist'], function ($v, $k){
                        if (!empty($v)) {
                            if (preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', $k)) {
                                return true;
                            }
                        }
                        return false;
                    }, ARRAY_FILTER_USE_BOTH)),
                ];
            }
        }
        // server routes: список действует только в режиме «по списку»;
        // выключенный пункт правила не создаёт (уйдёт напрямую), с outbound'ом — через него
        if ($route === 'rules') {
            $groups = [];
            foreach ((array) ($c['warplist'] ?? []) as $value => $target) {
                if (empty($target) || $target === 'default') {
                    continue;
                }
                $to = (true === $target || 'warp' === $target) ? 'warp' : ($ext[(string) $target] ?? '');
                if ($to === '') {
                    continue;
                }
                $groups[$to][] = (string) $value;
            }
            foreach ($groups as $to => $values) {
                [$domains, $ips] = $this->splitRoutes($values);
                if (!empty($domains)) {
                    $rules[] = [
                        "type"        => "field",
                        "outboundTag" => $to,
                        "domain"      => $domains,
                    ];
                }
                if (!empty($ips)) {
                    $rules[] = [
                        "type"        => "field",
                        "outboundTag" => $to,
                        "ip"          => $ips,
                    ];
                }
            }
        }
        // режим «всё в outbound»: остальной трафик идёт в выбранный узел
        if ($route !== 'rules' && $route !== 'none' && $tag !== '') {
            // выбран конкретный outbound (warp или профиль): весь остальной трафик идёт туда
            $rules[] = [
                "type"        => "field",
                "outboundTag" => $tag,
                "network"     => "tcp,udp",
            ];
        }
        $xr['routing']['rules'] = $rules ?: [];
        $this->restartXray($xr);
    }

    public function reverse(int $count)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} list domains separated by commas",
            $this->input['message_id'],
            reply: 'list domains separated by commas',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'addReverse',
            'args'          => [$count],
        ];
    }

    public function addReverse(string $domains, int $count)
    {
        $domains = explode(',', $domains);
        $domains = array_filter($domains, fn($x) => !empty(trim($x)));
        if (!empty($domains)) {
            $conf = $this->getPacConf();
            foreach ($domains as $k => $v) {
                $conf['reverselist'][idn_to_ascii(trim($v))] = true;
            }
            ksort($conf['reverselist']);
            $this->setPacConf($conf);
            $page = (int) floor(array_search($v, array_keys($conf['reverselist'])) / $count);
        }
        $page = $page ?: -2;
        $this->menu('reverselist', $page);
    }

    public function subzones(int $count)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} list subdomains separated by commas",
            $this->input['message_id'],
            reply: 'list subdomains separated by commas',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'addSubzones',
            'args'          => [$count],
        ];
    }

    public function addSubzones(string $domains, int $count)
    {
        $domains = explode(',', $domains);
        $domains = array_filter($domains, fn($x) => !empty(trim($x)));
        if (!empty($domains)) {
            $conf = $this->getPacConf();
            foreach ($domains as $k => $v) {
                $conf['subzoneslist'][idn_to_ascii(trim($v))] = true;
            }
            ksort($conf['subzoneslist']);
            $this->setPacConf($conf);
            $page = (int) floor(array_search($v, array_keys($conf['subzoneslist'])) / $count);
        }
        $page = $page ?: -2;
        $this->menu('subzoneslist', $page);
    }

    public function exclude(int $count)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter regular expression",
            $this->input['message_id'],
            reply: 'enter regular expression',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'addExclude',
            'args'          => [$count],
        ];
    }

    public function addExclude(string $reg, int $count)
    {
        $reg = trim($reg);
        if (!empty($reg)) {
            $conf = $this->getPacConf();
            $conf['excludelist'][$reg] = true;
            ksort($conf['excludelist']);
            $this->setPacConf($conf);
            $page = (int) floor(array_search($reg, array_keys($conf['excludelist'])) / $count);
        }
        $page = $page ?: -2;
        $this->menu('excludelist', $page);
    }

    public function addPeer()
    {
        $this->createPeer(name: 'all');
    }

    public function config()
    {
        $conf = $this->createConfig($this->readConfig());
        $data = [
            [
                [
                    'text'          => $this->i18n('back'),
                    'callback_data' => "/menu",
                ],
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            "Server config:\n\n<code>$conf</code>",
            $data,
        );
    }

    public function deletePeer($client, $page, $menu = true)
    {
        $conf = $this->readConfig();
        $this->deleteClient($client);
        unset($conf['peers'][$client]);
        $this->restartWG($this->createConfig($conf));
        if ($menu) {
            $this->menu('wg', $page);
        }
    }

    public function dnsPeer($client, $page)
    {
        $clients = $this->readClients();
        $clients[$client]['interface']['DNS'] = '10.10.0.5';
        $this->saveClients($clients);
        $this->menu('client', "{$client}_$page");
    }

    public function deletednsPeer($client, $page)
    {
        $clients = $this->readClients();
        unset($clients[$client]['interface']['DNS']);
        $this->saveClients($clients);
        $this->menu('client', "{$client}_$page");
    }

    public function pad($text, $length, $symbol = ' ')
    {
        for ($i = 0; $i < $length; $i++) {
            $text .= $symbol;
        }
        return $text;
    }

    public function getTitleWG()
    {
        $instance = $this->wgInstance();
        $c        = $this->getPacConf();
        $title    = $this->i18n(!empty($c[$this->wgKey($instance) . 'amnezia']) ? 'amnezia' : 'wg_title');
        // номер инстанса 1/2, а не индекс 0/1 из pac.json — иначе непонятно, какой контейнер открыт
        return $title . ' ' . ($instance + 1);
    }

    public function statusWg(int $page = 0)
    {
        $instance = $this->wgInstance();
        $key      = $this->wgKey($instance);
        $c        = $this->getPacConf();
        $conf     = $this->readConfig($instance);
        $status   = $this->readStatus($instance);
        if (empty($status)) {
            return [
                'text' => "Menu -> " . $this->getTitleWG() . "\n\nerror status",
                'data' => [[
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/menu",
                    ],
                ]],
            ];
        }
        // клиенты и таблица пиров листаются ОДНИМ счётчиком страниц: раньше навигацию
        // рисовал только список конфигов (getClients), поэтому при малом числе клиентов
        // вторая страница пиров была недоступна, а при большем числе страниц у клиентов
        // таблица пиров «залипала» на первой странице
        $limit = max(1, (int) $this->limit);
        $pages = max(1, (int) ceil(max(count($this->readClients($instance)), count($conf['peers'] ?? [])) / $limit));
        if ($page == -2) {
            // -2 = последняя страница (после добавления/удаления)
            $page = $pages - 1;
        } elseif ($page >= 0) {
            // -1 оставляем как «всё без постраничности»
            $page = min($page, $pages - 1);
        }
        $clients = $this->getClients($page, $instance);
        $bt      = $c[$key . 'blocktorrent'] ?? false;
        $ex      = $c[$key . 'exchange'] ?? false;
        $dns     = $c[$key . 'dns'] ?? false;
        $mtu     = $c[$key . 'mtu'] ?? $this->mtu;
        $am      = $c[$key . 'amnezia'] ?? false;
        $end     = $c[$key . 'endpoint'] ?? false;

        $text = [];
        $ver  = $this->amneziaVer($instance);
        if (!empty($am)) {
            // только чтение: рендер меню не должен генерировать и сохранять ключи
            $ak     = $this->amneziaKeys(null, $instance, false);
            $text[] = '<code>amnezia: ' . htmlspecialchars($ver) . '</code>';
            if ($ver === '3.1' && !empty($c['awg_for_vless'])) {
                $text[] = 'note: awg for vless works up to version 2';
            }
            if (!empty($ak)) {
                $text[] = '<code>' . implode("\n", array_map(fn($k, $v) => htmlspecialchars($k) . ': ' . htmlspecialchars($v), array_keys($ak), $ak)) . "</code>\n";
            }
        }
        $data   = [
            [
                [
                    'text'          => $this->i18n(!$bt ? 'on' : 'off') . " {$this->i18n('torrent')} ",
                    'callback_data' => "/switchTorrent $page",
                ],
                [
                    'text'          => $this->i18n(!$ex ? 'on' : 'off') . " {$this->i18n('exchange')} ",
                    'callback_data' => "/switchExchange $page",
                ],
                [
                    'text'          =>  $this->i18n('listSubnet') . ' (' . count((array) ($c['subnets'] ?? [])) . ')',
                    'callback_data' => "/subnet $page",
                ],
            ],
            [
                [
                    'text'          =>  $this->i18n('defaultDNS') . ': ' . ($dns ?: $this->dns),
                    'callback_data' => "/defaultDNS $page",
                ],
                [
                    'text'          =>  $this->i18n('defaultMTU') . ': ' . $mtu,
                    'callback_data' => "/defaultMTU $page",
                ],
            ],
            [
                [
                    'text'          => $this->i18n('endpoint') . ': ' . ($end ? $this->ip : $this->getDomain()),
                    'callback_data' => "/switchEndpoint $page",
                ],
            ],
            [
                [
                    'text'          =>  $this->i18n('add peer'),
                    'callback_data' => "/menu addpeer $page",
                ],
            ],
        ];
        if (!empty($am)) {
            $row = [
                [
                    'text'          => "reset obf-keys",
                    'callback_data' => "/resetAmnezia $page",
                ],
            ];
            if ($ver !== '1') {
                $row[] = [
                    'text'          => 'reduce to ' . ($ver === '3.1' ? '2' : '1'),
                    'callback_data' => "/reduceAmnezia $page",
                ];
            }
            if ($ver !== '3.1') {
                $row[] = [
                    'text'          => 'upgrade to ' . ($ver === '1' ? '2' : '3.1'),
                    'callback_data' => "/upgradeAmnezia $page",
                ];
            }
            array_unshift($data, $row);
        }
        $switch = [
            [
                'text'          => $this->i18n($am ? 'on' : 'off') . " amnezia",
                'callback_data' => "/switchAmnezia $page",
            ],
        ];
        if (!empty($am)) {
            $switch[] = [
                'text'          => 'check',
                'callback_data' => "/amneziaCheck $page",
            ];
        }
        array_unshift($data, $switch);
        if ($clients) {
            $data = array_merge($data, $clients);
        }
        if (!empty($conf['peers'])) {
            if ($page >= 0) {
                $conf['peers'] = array_slice($conf['peers'], $page * $limit, $limit, true);
            }
            foreach ($conf['peers'] as $k => $v) {
                if (!empty($v['# PublicKey'])) {
                    $conf['peers'][$k]['online'] = 'off';
                } else {
                    $conf['peers'][$k]['status'] = $status ? $this->getStatusPeer($v['PublicKey'], $status['peers']) : 'error';
                    $conf['peers'][$k]['online'] = preg_match('~^(\d+ seconds|[12] minute)~', $conf['peers'][$k]['status']['latest handshake']) ? 'online' : '';
                }
            }
            foreach ($conf['peers'] as $k => $v) {
                if (empty($v['# PublicKey'])) {
                    preg_match_all('~([0-9.]+\.?)\s(\w+)~', $v['status']['transfer'], $m);
                    $tr = $m[0] ? ceil($m[1][1]) . '↓' . substr($m[2][1], 0, 1) . '/' . ceil($m[1][0]) . '↑' . substr($m[2][0], 0, 1) : '';
                } else {
                    $tr = '';
                }
                $t = [
                    'name'    => $this->getName($v),
                    'time'    => !empty($v['## time']) ? $this->getTime(strtotime($v['## time'])) : '',
                    'status'  => $v['online'] == 'off' ? '🚷' : $this->i18n($v['online'] ? 'on' : 'off'),
                    'traffic' => $tr,
                ];
                $pad = [
                    'name'    => max(mb_strlen($t['name']), $pad['name'] ?? 0),
                    'time'    => max($t['time'] == '♾' ? 4 : mb_strlen($t['time']), $pad['time'] ?? 0),
                    'status'  => max(mb_strlen($t['status']), $pad['status'] ?? 0),
                    'traffic' => max(mb_strlen($t['traffic']), $pad['traffic'] ?? 0),
                ];
                $peers[] = $t;
            }
            foreach ($peers as $k => $v) {
                $text[] = implode('', [
                    $this->pad($v['name'], $pad['name'] - mb_strlen($v['name'])),
                    $this->pad(" {$v['time']}", $pad['time'] - mb_strlen($v['time'])),
                    $this->pad($v['status'], $pad['status'] - mb_strlen($v['status'])),
                    $this->pad(" {$v['traffic']}", $pad['traffic'] - mb_strlen($v['traffic'])),
                ]);
            }
        }
        $text = "Menu -> " . $this->getTitleWG() . "\n\n<code>" . implode(PHP_EOL, $text ?: []) . '</code>';
        if ($pages > 1 && $page >= 0) {
            $data[] = [
                [
                    'text'          => '<<',
                    'callback_data' => "/menu wg " . ($page - 1 >= 0 ? $page - 1 : $pages - 1),
                ],
                [
                    'text'          => ($page + 1) . '/' . $pages,
                    'callback_data' => "/menu wg $page",
                ],
                [
                    'text'          => '>>',
                    'callback_data' => "/menu wg " . ($page < $pages - 1 ? $page + 1 : 0),
                ],
            ];
        }
        $data[] = [
            [
                'text'          =>  $this->i18n('update status'),
                'callback_data' => "/menu wg $page",
            ],
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ]
        ];
        return [
            'text' => $text,
            'data' => $data,
        ];
    }

    public function defaultDNS($page = 0)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter dns separated by commas",
            $this->input['message_id'],
            reply: 'enter dns separated by commas',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setDNS',
            'args'           => [$page],
        ];
    }

    public function defaultMTU($page = 0)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter MTU",
            $this->input['message_id'],
            reply: 'enter MTU',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setMTU',
            'args'           => [$page],
        ];
    }

    public function changeMTU($client, $page = 0)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter MTU",
            $this->input['message_id'],
            reply: 'enter MTU',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'changeClientMTU',
            'args'           => [$client, $page],
        ];
    }

    public function setDNS($text, $page = 0)
    {
        $key = $this->wgKey() . 'dns';
        $this->patchPacConf([$key => $text ?: null]);
        $this->menu('wg', $page);
    }

    public function setMTU($text, $page = 0)
    {
        $key = $this->wgKey() . 'mtu';
        $this->patchPacConf([$key => $text ?: null]);
        $this->menu('wg', $page);
    }

    public function changeClientMTU($text, $client, $page = 0)
    {
        $clients = $this->readClients();
        if (!empty((int) $text)) {
            $clients[$client]['interface']['MTU'] = $text;
        } else {
            unset($clients[$client]['interface']['MTU']);
        }
        $this->saveClients($clients);
        $this->menu('client', "{$client}_$page");
    }

    public function subnetAdd($wgpage, $page, $openconnect)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter subnet separated by commas",
            $this->input['message_id'],
            reply: 'enter subnet separated by commas',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'subnetSave',
            'args'           => [$wgpage, $page, $openconnect],
        ];
    }

    public function subnetSave($text, $wgpage, $page, $openconnect)
    {
        $c = $this->getPacConf();
        $subnets = explode(',', $text);
        if ($subnets) {
            $c['subnets'] = array_merge($c['subnets'] ?: [], array_filter(array_map(fn ($e) => trim($e), $subnets)));
            $this->setPacConf($c);
            $page = floor(count($c['subnets']) / $this->limit);
        }
        if (!empty($openconnect)) {
            $this->ocservRoute();
        }
        $this->subnet($wgpage, $page, $openconnect);
    }

    public function subnetDelete($wgpage, $k, $page = 0, $openconnect = 0)
    {
        $c = $this->getPacConf();
        unset($c['subnets'][$k]);
        $this->setPacConf($c);
        if (!empty($openconnect)) {
            $this->ocservRoute();
        }
        $this->subnet($wgpage, $page, $openconnect);
    }

    public function ocservRoute()
    {
        $p = $this->getPacConf();
        $c = file_get_contents('/config/ocserv.conf');
        $t = preg_replace('~^route[^\n]+~sm', '', $c);
        if (!empty($p['subnets'])) {
            foreach ($p['subnets'] as $v) {
                if (preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}/\d{1,2}~', $v)) {
                    $t .= "route = $v";
                    $flag = true;
                }
            }
            if (empty($flag)) {
                $t .= 'route = default';
            }
        } else {
            $t .= 'route = default';
        }
        $this->restartOcserv($t);
    }

    public function calc()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter like '10.0.0.0/24, -10.0.0.5/32'",
            $this->input['message_id'],
            reply: 'enter like \'10.0.0.0/24, -10.0.0.5/32\'',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'calcSubnet',
            'args'           => [],
        ];
    }

    public function calcSubnet($text)
    {
        $text = explode(',', $text);
        $text = array_map(fn ($e) => trim($e), $text);
        if (!empty($text)) {
            foreach ($text as $k => $v) {
                if (preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}/\d{1,2}~', $v)) {
                    $include[] = $v;
                }
                if (preg_match('~^-(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}/\d{1,2})~', $v, $m)) {
                    $exclude[] = $m[1];
                }
            }
        }
        if (!empty($include)) {
            foreach ($include as $k => $v) {
                $t = explode('/', $v);
                $include[$k] = [ip2long($t[0]), ip2long($t[0]) + (1 << (32 - $t[1])) - 1];
            }
            if (!empty($exclude)) {
                foreach ($exclude as $k => $v) {
                    $t = explode('/', $v);
                    $exclude[$k] = [ip2long($t[0]), ip2long($t[0]) + (1 << (32 - $t[1])) - 1];
                }
            }
            $c = new Calc();
            $r = $c->prepare($include, $exclude ?: []);
            if (!empty($r)) {
                $t = [];
                foreach ($r as $k => $v) {
                    $t = array_merge($t, $c->toCIDR($v[0], $v[1]));
                }
                $this->send($this->input['chat'], '<pre>' . implode(', ', $t) . '</pre>');
            }
        }
    }

    public function subnet($wgpage = 0, $page = 0, $openconnect = 0)
    {
        $count  = $this->limit;
        $text   = 'Menu -> ' . ($openconnect ? 'Openconnect' : 'Wireguard') . ' -> ' . $this->i18n('listSubnet') . "\n";
        $data[] = [
            [
                'text'          => $this->i18n('calc'),
                'callback_data' => "/calc",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => "/subnetAdd {$wgpage}_{$page}_$openconnect",
            ],
        ];
        $subnets = $this->getPacConf()['subnets'];
        if (!empty($subnets)) {
            $all     = (int) ceil(count($subnets) / $count);
            $page    = min($page, $all - 1);
            $page    = $page == -2 ? $all - 1 : $page;
            $subnets = $page != -1 ? array_slice($subnets, $page * $count, $count, true) : $subnets;
            foreach ($subnets as $k => $v) {
                $data[] = [
                    [
                        'text'          => $this->i18n('delete') . " $v",
                        'callback_data' => "/subnetDelete {$wgpage}_{$k}_{$page}_$openconnect",
                    ],
                ];
            }
            if ($page != -1 && $all > 1) {
                $data[] = [
                    [
                        'text'          => '<<',
                        'callback_data' => "/subnet {$wgpage}_" . ($page - 1 >= 0 ? $page - 1 : $all - 1) . ($openconnect ? '_1' : ''),
                    ],
                    [
                        'text'          => ($page + 1) . '/' . $all,
                        'callback_data' => "/subnet {$wgpage}_$page" . ($openconnect ? '_1' : ''),
                    ],
                    [
                        'text'          => '>>',
                        'callback_data' => "/subnet {$wgpage}_" . ($page < $all - 1 ? $page + 1 : 0) . ($openconnect ? '_1' : ''),
                    ],
                ];
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => $openconnect ? '/menu oc' : "/menu wg $wgpage",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $text,
            $data ?: false,
        );
    }

    public function changeAllowedIps($k, $page = 0)
    {
        $clients = $this->readClients();
        $name    = $this->getName($clients[$k]['interface']);
        $text    = "Menu -> Wireguard -> $name -> Change AllowedIPs\n\n";
        $data[]  = [
            [
                'text'          =>  $this->i18n('all traffic'),
                'callback_data' => "/changeIps all_{$k}_$page",
            ]
        ];
        $data[] = [
            [
                'text'          =>  $this->i18n('subnet'),
                'callback_data' => "/changeIps subnet_{$k}_$page",
            ]
        ];
        if ($this->getPacConf()['subnets']) {
            $data[] = [
                [
                    'text'          =>  $this->i18n('listSubnet'),
                    'callback_data' => "/changeIps list_{$k}_$page",
                ]
            ];
        }
        $data[] = [
            [
                'text'          =>  $this->i18n('proxy ip'),
                'callback_data' => "/changeIps proxy_{$k}_$page",
            ]
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu client {$k}_$page",
            ]
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $text,
            $data ?: false,
        );
    }

    public function changeIps($type, $k, $page = 0)
    {
        switch ($type) {
            case 'all':
                $this->setIps('0.0.0.0/0', $k, $page);
                break;
            case 'subnet':
                $r = $this->send(
                    $this->input['chat'],
                    "@{$this->input['username']} list subnets separated by commas",
                    $this->input['message_id'],
                    reply: 'list subnets separated by commas',
                );
                $_SESSION['reply'][$r['result']['message_id']] = [
                    'start_message' => $this->input['message_id'],
                    'callback'      => 'setIps',
                    'args'          => [$k, $page],
                ];
                break;
            case 'list':
                $this->setIps(implode(',', $this->getPacConf()['subnets']), $k, $page);
                break;
            case 'proxy':
                $this->setIps(trim($this->dockerExecOut("getent hosts proxy | awk '{ print $1 }'")) . '/32', $k, $page);
                break;
        }
    }

    public function setIps($ips, $k, $page = 0)
    {
        $clients = $this->readClients();
        $clients[$k]['peers'][0]['AllowedIPs'] = $ips;
        $this->saveClients($clients);
        $this->menu('client', "{$k}_$page");
    }

    public function getAmneziaShortLink($client)
    {
        $instance      = $this->wgInstance();
        $key           = $this->wgKey($instance);
        $pac           = $this->getPacConf();
        $domain        = !empty($pac[$key . 'endpoint']) ? $this->ip : $this->getDomain();
        $dnsRaw        = ($client['interface']['DNS'] ?? '') ?: ($pac[$key . 'dns'] ?? '') ?: $this->dns;
        $dns           = array_map('trim', explode(',', $dnsRaw));
        $ports         = $this->getPorts();
        $wgPort        = (int) $ports[$this->wgName($instance)]['port'];
        $protoVer      = $this->amneziaVer($instance);
        $amneziaKeys   = $this->amneziaKeys(null, $instance);
        $containerName = $protoVer === "1" ? "amnezia-awg" : "amnezia-awg2";
        $c             = [
            "containers" => [
                [
                    "awg" => [
                        "isThirdPartyConfig" => true,
                        "last_config" => json_encode(array_merge(array_map('strval', $amneziaKeys), [
                            "protocol_version" => $protoVer,
                            "client_ip"        => $client['interface']['Address'],
                            "client_priv_key"  => $client['interface']['PrivateKey'],
                            "client_pub_key"   => "0",
                            "config"           => $this->createConfig($client, $instance),
                            "hostName"         => $domain,
                            "port"             => $wgPort,
                            "psk_key"          => $client['peers'][0]['PresharedKey'],
                            "server_pub_key"   => $client['peers'][0]['PublicKey'],
                            "allowed_ips"      => array_map('trim', explode(',', $client['peers'][0]['AllowedIPs'])),
                            "persistent_keep_alive" => "25",
                            "mtu"              => (string) (($pac[$key . 'mtu'] ?? '') ?: $this->mtu)
                        ])),
                        "port" => $wgPort,
                        "transport_proto" => "udp",
                        "protocol_version" => $protoVer
                    ],
                    "container" => $containerName
                ]
            ],
            "defaultContainer"  => $containerName,
            "description"       => $client['interface']['## name'],
            "dns1"              => $dns[0] ?? '',
            "dns2"              => $dns[1] ?? '',
            "hostName"          => $domain,
            "isThirdPartyConfig" => true
        ];
        $json = json_encode($c);
        $proc = proc_open('python amnezia.py', [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], $json);
        fclose($pipes[0]);
        $result = trim(stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        proc_close($proc);
        return $result;
    }

    public function setAsVlessTransport($k, $page)
    {
        $c   = $this->getPacConf();
        $key = $this->wgKey() . ':' . $k;
        if (($c['awg_for_vless'] ?? '') === $key) {
            unset($c['awg_for_vless']);
        } else {
            $c['awg_for_vless'] = $key;
        }
        $this->setPacConf($c);
        $this->menu('wg', $page);
    }

    public function getAwgVless()
    {
        $c = $this->getPacConf();
        if (empty($c['awg_for_vless'])) {
            return false;
        }
        $container = explode(':', $c['awg_for_vless'])[0] ?? '';
        $client    = explode(':', $c['awg_for_vless'])[1] ?? false;
        // поддерживаем и новый формат ('wg1_'), и старый ('wg1') из предыдущих версий
        $instance  = in_array($container, ['wg1', 'wg1_'], true) ? 1 : 0;
        $prefix    = $this->wgKey($instance);

        $clients = $this->readClients($instance);
        if ($client === false || empty($clients[$client])) {
            return false;
        }
        return [
            "amnezia-wg-option" => $this->amneziaCompatKeys($prefix),
            "pre-shared-key"    => $c["{$prefix}presharedkey"] ?? '',
            "server"            => explode(':', $clients[$client]['peers'][0]['Endpoint'])[0],
            "port"              => explode(':', $clients[$client]['peers'][0]['Endpoint'])[1],
            "ip"                => explode('/', $clients[$client]['interface']['Address'])[0],
            "private-key"       => $clients[$client]['interface']['PrivateKey'],
            "public-key"        => $clients[$client]['peers'][0]['PublicKey'],
            "mtu"               => $c["{$prefix}mtu"] ?? $this->mtu,
        ];

    }

    public function getClient($client, $page)
    {
        $clients = $this->readClients();
        if ($clients) {
            $name = $this->getName($clients[$client]['interface']);
            $conf = htmlspecialchars($this->createConfig($clients[$client]));
            if ($this->getWGType() == 'awg') {
                $sl = $this->getAmneziaShortLink($clients[$client]);
            }
            return [
                'text' => "<pre>$conf</pre>\n\n<code>$sl</code>\n\n<b>$name</b> ({$this->getTitleWG()})",
                'data' => [
                    [
                        [
                            'text'          =>  $this->i18n('rename'),
                            'callback_data' => "/rename {$client}_$page",
                        ],
                        [
                            'text'          =>  $this->i18n('timer'),
                            'callback_data' => "/timer {$client}_$page",
                        ],
                    ],
                    [
                        [
                            'text'          => $this->i18n('show QR'),
                            'callback_data' => "/qr $client",
                        ],
                        [
                            'text'          => $this->i18n('download config'),
                            'callback_data' => "/download $client",
                        ],
                    ],
                    [
                        [
                            'text'          => $this->i18n($clients[$client]['# off'] ? 'off' : 'on'),
                            'callback_data' => "/switchClient {$client}_$page",
                        ],
                        [
                            'text'          => $this->i18n($clients[$client]['interface']['DNS'] ? 'delete internal dns' : 'set internal dns'),
                            'callback_data' => "/" . ($clients[$client]['interface']['DNS'] ? 'delete' : '') . "dns {$client}_$page",
                        ],
                    ],
                    [
                        [
                            'text'          => $this->i18n('AllowedIPs'),
                            'callback_data' => "/changeAllowedIps {$client}_$page",
                        ],
                    ],
                    [
                        [
                            'text'          => $this->i18n('MTU') . " " . (($clients[$client]['interface']['MTU'] ?? '') ?: (($this->getPacConf()[$this->getInstanceWG(1) . 'mtu'] ?? '') ?: $this->mtu)),
                            'callback_data' => "/changeMTU {$client}_$page",
                        ],
                    ],
                    [
                        [
                            'text'          => $this->i18n('delete'),
                            'callback_data' => "/delete {$client}_$page",
                        ],
                        [
                            'text'          => $this->i18n('back'),
                            'callback_data' => "/menu wg $page",
                        ],
                    ],
                ],
            ];
        }
        return [
            'text' => "no clients",
            'data' => false
        ];
    }

    public function setVlessLink($cl, $wg, $page_wg = 0)
    {
        $c = $this->getXray();
        $w = $this->readClients();
        $privatekey = $w[$wg]['interface']['PrivateKey'];
        foreach ($c['inbounds'][0]['settings']['clients'] as $i => $j) {
            if ($i == $cl) {
                $c['inbounds'][0]['settings']['clients'][$i]['awg'] = $privatekey;
            } elseif (!empty($j['awg']) && $j['awg'] == $privatekey) {
                unset($c['inbounds'][0]['settings']['clients'][$i]['awg']);
            }
        }
        $this->restartXray($c, 1);
        $this->menu('wg', $page_wg);
    }

    public function unsetVlessLink($wg, $page_wg = 0)
    {
        $c = $this->getXray();
        $w = $this->readClients();
        $privatekey = $w[$wg]['interface']['PrivateKey'];
        foreach ($c['inbounds'][0]['settings']['clients'] as $i => $j) {
            if (!empty($j['awg']) && $j['awg'] == $privatekey) {
                unset($c['inbounds'][0]['settings']['clients'][$i]['awg']);
            }
        }
        $this->restartXray($c, 1);
        $this->menu('wg', $page_wg);
    }

    public function choiceVless($i, $page_wg = 0, $page_vl = 0)
    {
        $c = $this->getXray();

        $text[] = "Menu -> " . $this->i18n('link awg');

        $data[] = [
            [
                'text'          => $this->i18n('delete'),
                'callback_data' => "/unsetVlessLink {$i}_$page_wg",
            ],
        ];

        $clients = array_filter($c['inbounds'][0]['settings']['clients'], fn($e) => empty($e['off']));
        uasort($clients, fn($a, $b) => ($a['time'] ?: PHP_INT_MAX) <=> ($b['time'] ?: PHP_INT_MAX));

        $all     = (int) ceil(count($clients) / $this->limit);
        $page_vl = min($page_vl, $all - 1);
        $page_vl = $page_vl == -2 ? $all - 1 : $page_vl;
        $clients = $page_vl != -1 ? array_slice($clients, $page_vl * $this->limit, $this->limit, true) : $clients;
        foreach ($clients as $k => $v) {
            $data[]   = [
                [
                    'text'          => "{$v['email']}",
                    'callback_data' => "/setVlessLink {$k}_{$i}_$page_wg",
                ],
            ];
        }
        if ($page_vl != -1 && $all > 1) {
            $data[] = [
                [
                    'text'          => '<<',
                    'callback_data' => "/choiceVless {$i}_{$page_wg}_" . ($page_vl - 1 >= 0 ? $page_vl - 1 : $all - 1),
                ],
                [
                    'text'          => ($page_vl + 1) . '/' . $all,
                    'callback_data' => "/choiceVless {$i}_{$page_wg}_$page_vl",
                ],
                [
                    'text'          => '>>',
                    'callback_data' => "/choiceVless {$i}_{$page_wg}_" . ($page_vl < $all - 1 ? $page_vl + 1 : 0),
                ],
            ];
        }

        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu wg $page_wg",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?? ['...']),
            $data ?: false,
        );
    }

    // конфиги клиентов на страницу $page (-1 — всё без порезки). Навигацию рисует
    // вызывающий экран: в статусе wg одним счётчиком листаются и конфиги, и таблица пиров.
    public function getClients(int $page, ?int $instance = null): array
    {
        $limit   = max(1, (int) $this->limit);
        $clients = $this->readClients($instance);
        if (empty($clients)) {
            return [];
        }
        if ($page >= 0) {
            $clients = array_slice($clients, $page * $limit, $limit, true);
        }
        if (!empty($clients)) {
            $c = $this->getXray();
            foreach ($clients as $k => $v) {
                $vless = false;
                foreach ($c['inbounds'][0]['settings']['clients'] as $vl) {
                    if (!empty($vl['awg']) && $vl['awg'] == $v['interface']['PrivateKey']) {
                        $vless = $vl['email'];
                        break;
                    }
                }
                $data[] = [
                    [
                        'text'          => $this->getName($v['interface']),
                        'callback_data' => "/menu client {$k}_$page",
                    ],
                    [
                        'text'          => $this->i18n('vless') . ': ' . $this->i18n($vless != false ? 'on' : 'off') . ($vless != false ? " $vless" : ''),
                        'callback_data' => "/choiceVless {$k}_{$page}_0",
                    ],
                ];
            }
        }
        return $data ?? [];
    }

    public function sizeFormat($bytes)
    {
        if (floor($bytes / 1024 ** 2) > 0) {
            $r = round($bytes / 1024 ** 2, 2) . 'MB';
        } elseif (floor($bytes / 1024) > 0) {
            $r = round($bytes / 1024, 2) . 'KB';
        } else {
            $r = $bytes . 'B';
        }
        return $r;
    }

    public function addCommunityFilter()
    {
        $pac = $this->getPacConf();
        $l   = array_filter(array_map(fn($e) => trim($e), explode("\n", file_get_contents('https://community.antifilter.download/list/domains.lst'))));
        if (!empty($l)) {
            foreach ($l as $k => $v) {
                $pac['includelist'][$v] = true;
            }
        }
        $this->setPacConf($pac);
        $this->pacUpdate();
    }

    public function addLegizFilter()
    {
        $pac = $this->getPacConf();
        $l   = array_filter(array_map(fn($e) => trim($e), explode("\n", file_get_contents('https://github.com/legiz-ru/sb-rule-sets/raw/main/ru-bundle.lst'))));
        if (!empty($l)) {
            foreach ($l as $k => $v) {
                $pac['includelist'][$v] = true;
            }
        }
        $this->setPacConf($pac);
        $this->pacUpdate();
    }

    public function pacMenu($page = 0)
    {
        unset($_SESSION['proxylistentry']);
        $rmpac  = stat(__DIR__ . '/zapretlists/rmpac');
        $rpac   = stat(__DIR__ . '/zapretlists/rpac');
        $mpac   = stat(__DIR__ . '/zapretlists/mpac');
        $pac    = stat(__DIR__ . '/zapretlists/pac');
        $conf   = $this->getPacConf();
        $ip     = $this->getDomain();
        $hash   = $this->getHashBot();
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $text   = <<<text
                Menu -> pac
                text;
        // сколько доменов добавлено в список PAC (includelist)
        $text  .= "\n\ndomains: " . count((array) ($conf['includelist'] ?? []));
        if ($pac) {
            $pac['time']  = date('d.m.Y H:i:s', $pac['mtime']);
            $pac['sz']    = $this->sizeFormat($pac['size']);
            $text .= <<<text


                    <b>PAC ({$pac['time']} / {$pac['sz']}):</b>
                    <code>$scheme://$ip/pac$hash?a=127.0.0.1&p=1080</code>
                    text;
            $urls[0][] = [
                'text'    => "PAC",
                'web_app' => ['url'  => "https://$ip/pac$hash&a=127.0.0.1&p=1080"],
            ];
        }
        if ($mpac) {
            $mpac['time']  = date('d.m.Y H:i:s', $mpac['mtime']);
            $mpac['sz']    = $this->sizeFormat($mpac['size']);
            $text .= <<<text


                    <b>Shadowsocks-android PAC ({$mpac['time']} / {$mpac['sz']}):</b>
                    <code>$scheme://$ip/pac$hash&t=mpac</code>
                    text;
            $urls[0][] = [
                'text'    => "PAC ShadowSocks(Android)",
                'web_app' => ['url'  => "https://$ip/pac$hash&t=mpac"],
            ];
        }
        if ($rpac) {
            $rpac['time']  = date('d.m.Y H:i:s', $rpac['mtime']);
            $rpac['sz']    = $this->sizeFormat($rpac['size']);
            $text .= <<<text


                    <b>Reverse PAC ({$rpac['time']} / {$rpac['sz']}):</b>
                    <code>$scheme://$ip/pac$hash&t=rpac&a=127.0.0.1&p=1080</code>
                    text;
            $urls[0][] = [
                'text' => "Reverse PAC",
                'url'  => "$scheme://$ip/pac$hash&t=rpac",
            ];
            $urls[1][] = [
                'text' => "Reverse PAC Wireguard proxy",
                'url'  => "$scheme://$ip/pac$hash&t=rpac&a=10.10.0.3",
            ];
        }
        if ($rmpac) {
            $rmpac['time']  = date('d.m.Y H:i:s', $rmpac['mtime']);
            $rmpac['sz']    = $this->sizeFormat($rmpac['size']);
            $text .= <<<text


                    <b>Reverse shadowsocks-android PAC ({$rmpac['time']} / {$rmpac['sz']}):</b>
                    <code>$scheme://$ip/pac$hash&t=rmpac</code>
                    text;
            $urls[2][] = [
                'text' => "Reverse PAC SS(Android)",
                'url'  => "$scheme://$ip/pac$hash&t=rmpac",
            ];
        }
        if ($urls) {
            $data = $urls;
        }
        $data[] = [
            [
                'text'          => $this->i18n('add') . ' community antifilter',
                'callback_data' => "/addCommunityFilter",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('add') . ' ru-bundle',
                'callback_data' => "/addLegizFilter",
            ],
        ];
        $data   = array_merge($data, $this->listPac('includelist', $page, 'pacMenu')[0]);
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $text,
            $data ?: false,
        );
    }

    public function deleteYes($type)
    {
        $c = $this->getPacConf();
        unset($c[$type]);
        $this->setPacConf($c);
        // отвечаем на callback сразу (для includelist — updatepac.php после пересборки PAC),
        // иначе кнопка «yes» остаётся в состоянии загрузки
        if ($type !== 'includelist' && !empty($this->input['callback_id'])) {
            $this->answer($this->input['callback_id']);
        }
        switch ($type) {
            case 'includelist':
                $this->pacUpdate();
                break;
            case 'blocklist':
                $this->xtlsblock();
                break;
            case 'warplist':
                $this->xtlswarp();
                break;
            case 'packagelist':
                $this->xtlsapp();
                break;
            case 'processlist':
                $this->xtlsprocess();
                break;
            case 'tunpackage':
                $this->tunpackage();
                break;
            case 'tunprocess':
                $this->tunprocess();
                break;
            case 'rulessetlist':
                $this->xtlsrulesset();
                break;
            case 'externaloutbounds':
                $this->xtlsexternal();
                break;
        }
    }

    public function deleteAll($type)
    {
        switch ($type) {
            case 'includelist':
                $dir = 'PAC';
                break;
            case 'warplist':
                $dir = 'WARP';
                break;
            case 'blocklist':
                $dir = 'BLOCK';
                break;
            case 'packagelist':
                $dir = 'PACKAGE';
                break;
            case 'processlist':
                $dir = 'PROCESS';
                break;
            case 'tunpackage':
                $dir = 'TUN PACKAGE';
                break;
            case 'tunprocess':
                $dir = 'TUN PROCESS';
                break;
            case 'subnetlist':
                $dir = 'SUBNET';
                break;
            case 'rulessetlist':
                $dir = 'rulesset';
                break;
            case 'externaloutbounds':
                $dir = 'EXTERNAL OUTBOUNDS';
                break;
            default:
                $dir = strtoupper((string) $type);
                break;
        }
        $text   = <<<text
                Menu -> $dir -> delete all
                text;
        $data[] = [
            [
                'text'          => $this->i18n('yes'),
                'callback_data' => "/deleteYes $type",
            ],
        ];
        switch ($type) {
            case 'includelist':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/pacMenu 0",
                    ],
                ];
                break;
            case 'warplist':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/xtlswarp",
                    ],
                ];
                break;
            case 'blocklist':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/xtlsblock",
                    ],
                ];
                break;
            case 'packagelist':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/xtlsapp",
                    ],
                ];
                break;
            case 'processlist':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/xtlsprocess",
                    ],
                ];
                break;
            case 'tunpackage':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/tunpackage",
                    ],
                ];
                break;
            case 'tunprocess':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/tunprocess",
                    ],
                ];
                break;
            case 'subnetlist':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/xtlssubnet",
                    ],
                ];
                break;
            case 'rulessetlist':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/xtlsrulesset",
                    ],
                ];
                break;
            case 'externaloutbounds':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/xtlsexternal",
                    ],
                ];
                break;
        }
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $text,
            $data ?: false,
        );
    }

    public function exportList($type)
    {
        $list = (array) ($this->getPacConf()[$type] ?? []);
        if (!empty($list)) {
            $text = '';
            foreach ($list as $k => $v) {
                $text .= "$k;$v\n";
            }
            $this->sendFile(
                $this->input['chat'],
                new CURLStringFile($text, "$type.csv", 'application/csv'),
                to: $this->input['message_id'],
            );
        }
    }

    public function tunpackagemode()
    {
        $c = $this->getPacConf();
        $c['tunpackagemode'] = $c['tunpackagemode'] ? 0 : 1;
        $this->setPacConf($c);
        $this->tun();
    }

    public function tunprocessmode()
    {
        $c = $this->getPacConf();
        $c['tunprocessmode'] = $c['tunprocessmode'] ? 0 : 1;
        $this->setPacConf($c);
        $this->tun();
    }

    public function tunpackage($page = 0)
    {
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('package');
        $c      = $this->getPacConf();
        $text[] = 'mode: ' . $this->i18n(!empty($c['tunpackagemode']) ? 'exclude' : 'include');

        [$data] = $this->listPac('tunpackage', $page, 'tunpackage');
        // готовый список российских приложений для tun.exclude-package
        // ряд клавиатуры — массив кнопок, поэтому нужен ещё один уровень вложенности
        array_splice($data, 1, 0, [[
            [
                'text'          => $this->i18n('add') . ' ru-app-list',
                'callback_data' => "/addRuAppList",
            ],
        ]]);
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/tun",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    // добавляет в tun -> package список приложений из ru-app-list-tun.yaml
    // (mihomo: tun.exclude-package). Список по смыслу — исключения, поэтому включаем
    // режим exclude, иначе те же пакеты попали бы в tun.include-package и всё работало бы наоборот.
    public function addRuAppList()
    {
        $url = 'https://raw.githubusercontent.com/legiz-ru/mihomo-rule-sets/main/other/ru-app-list-tun.yaml';
        $ch  = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);

        $yaml = is_string($raw) && $raw !== '' ? @yaml_parse($raw) : [];
        $yaml = is_array($yaml) ? $yaml : [];
        $tun  = is_array($yaml['tun'] ?? null) ? $yaml['tun'] : [];
        $list = (array) ($tun['exclude-package'] ?? []);
        if (empty($list)) {
            $this->answer($this->input['callback_id'], 'download failed', true);
            $this->tunpackage();
            return;
        }

        $pac               = $this->getPacConf();
        $pac['tunpackage'] = (array) ($pac['tunpackage'] ?? []);
        $added             = 0;
        foreach ($list as $v) {
            $v = trim((string) $v);
            // android package name: буквы, цифры, точка, подчёркивание, дефис
            if ($v === '' || !preg_match('~^[A-Za-z0-9_.-]+$~', $v) || array_key_exists($v, $pac['tunpackage'])) {
                continue;
            }
            $pac['tunpackage'][$v] = true;
            $added++;
        }
        ksort($pac['tunpackage']);
        $pac['tunpackagemode'] = 1;
        $this->setPacConf($pac);
        $this->answer($this->input['callback_id'], "added: $added", true);
        $this->tunpackage();
    }

    public function tunprocess($page = 0)
    {
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('process');

        [$data] = $this->listPac('tunprocess', $page, 'tunprocess');
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/tun",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function xtlsblock($page = 0)
    {
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('routes') . ' -> block list';

        [$data] = $this->listPac('blocklist', $page, 'xtlsblock');
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function xtlswarp($page = 0)
    {
        $text   = [];
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('server routes');
        $text[] = htmlspecialchars($this->i18n('warp list note'), ENT_QUOTES) . ' (' . $this->i18n('server routing') . ': ' . $this->xrRouteName($this->xrRoute()) . ')';

        [$data, $rows] = $this->listPac('warplist', $page, 'xtlswarp');
        $text          = array_merge($text, $rows ?: []);
        $data[]        = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    // маршрут серверного ядра по кругу, применяется сразу (без перехода в список)
    public function xlRoute()
    {
        $c            = $this->getPacConf();
        $c['xrroute'] = $this->xrRouteNext();
        unset($c['xrexit'], $c['xrwarp'], $c['xrfinal'], $c['xrtarget']);
        $this->setPacConf($c);
        $this->xrayUpdateRules();
        $this->xray();
    }

    public function xtlsproxy($page = 0)
    {
        $_SESSION['proxylistentry'] = 1;
        $p = $this->getPacConf();
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('routes') . ' -> proxy list';
        [$data] = $this->listPac('includelist', $page, 'xtlsproxy');
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function appOutbound()
    {
        $p = $this->getPacConf();
        $p['app_outbound'] = !$p['app_outbound'];
        $p = $this->setPacConf($p);
        $this->xtlsapp();
    }

    public function domainsOutbound()
    {
        $p = $this->getPacConf();
        $p['domains_outbound'] = !$p['domains_outbound'];
        $p = $this->setPacConf($p);
        $this->xtlsproxy();
    }

    public function finalOutbound()
    {
        $p = $this->getPacConf();
        $p['final_outbound'] = !$p['final_outbound'];
        $p = $this->setPacConf($p);
        $this->routes();
    }

    public function processOutbound()
    {
        $p = $this->getPacConf();
        $p['process_outbound'] = !$p['process_outbound'];
        $p = $this->setPacConf($p);
        $this->xtlsprocess();
    }

    public function xtlsapp($page = 0)
    {
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('routes') . ' -> package list';

        [$data] = $this->listPac('packagelist', $page, 'xtlsapp');
        $p      = $this->getPacConf();
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function xtlsprocess($page = 0)
    {
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('routes') . ' -> process list';

        [$data] = $this->listPac('processlist', $page, 'xtlsprocess');
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function xtlssubnet($page = 0)
    {
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('routes') . ' -> subnet';

        [$data] = $this->listPac('subnetlist', $page, 'xtlssubnet');
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function xtlsexternal($page = 0)
    {
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('external outbounds');

        [$data, $tmp] = $this->listPac('externaloutbounds', $page, 'xtlsexternal');
        $text = array_merge($text, $tmp ?: []);
        $p = $this->getPacConf();
        $data[] = [
            [
                'text'          => $this->i18n('add to groups') . ': ' . $this->i18n(!empty($p['extgroup']) ? 'on' : 'off'),
                'callback_data' => "/extgroupmode",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/xray",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function extgroupmode()
    {
        $c = $this->getPacConf();
        $c['extgroup'] = empty($c['extgroup']) ? 1 : 0;
        $this->setPacConf($c);
        $this->xtlsexternal();
    }

    // список hosts: попадает в клиентские конфиги (xray dns.hosts / sing-box hosts-сервер / mihomo hosts)
    public function xtlshosts($page = 0)
    {
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('hosts');
        // поиск по домену или ip: фильтруем до постраничности, индекс кнопки 🗑 считается
        // по отфильтрованному списку (так же и в hostsDelete)
        $filter = $this->listFilter('hosts');
        $hosts  = $this->listFilterApply((array) ($this->getPacConf()['hosts'] ?? []), $filter, true, true);
        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => '/hostsAdd',
            ],
        ];
        $data[] = $this->listSearchRow('hosts', count($hosts));
        if (!empty($hosts)) {
            $all   = (int) ceil(count($hosts) / $this->limit);
            $page  = min($page, $all - 1);
            $page  = $page < 0 ? $all - 1 : $page;
            $slice = array_slice($hosts, $page * $this->limit, $this->limit, true);
            $i     = 0;
            foreach ($slice as $domain => $ip) {
                $text[] = '<code>' . htmlspecialchars($domain) . ' → ' . htmlspecialchars($ip) . '</code>';
                $data[] = [
                    [
                        'text'          => '🗑 ' . ($i + 1 + $page * $this->limit),
                        'callback_data' => '/hostsDelete ' . ($i + $page * $this->limit) . " $page",
                    ],
                ];
                $i++;
            }
            if ($all > 1) {
                $data[] = [
                    [
                        'text'          => '<<',
                        'callback_data' => "/xtlshosts " . ($page - 1 >= 0 ? $page - 1 : $all - 1),
                    ],
                    [
                        'text'          => ($page + 1) . '/' . $all,
                        'callback_data' => "/xtlshosts $page",
                    ],
                    [
                        'text'          => '>>',
                        'callback_data' => "/xtlshosts " . ($page < $all - 1 ? $page + 1 : 0),
                    ],
                ];
            }
            $data[] = [
                [
                    'text'          => $this->i18n('delete all'),
                    'callback_data' => '/hostsClear',
                ],
                [
                    'text'          => $this->i18n('export'),
                    'callback_data' => '/exportList hosts',
                ],
                [
                    'text'          => $this->i18n('import'),
                    'callback_data' => '/importList hosts',
                ],
            ];
        } else {
            $data[] = [
                [
                    'text'          => $this->i18n('import'),
                    'callback_data' => '/importList hosts',
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/xray",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function hostsAdd()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} " . $this->i18n('enter hosts'),
            $this->input['message_id'],
            reply: $this->i18n('enter hosts'),
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'hostsSave',
            'args'           => [],
        ];
    }

    public function hostsSave($text)
    {
        $pac   = $this->getPacConf();
        $hosts = (array) ($pac['hosts'] ?? []);
        $added = 0;
        foreach (preg_split('~\R~u', (string) $text) as $line) {
            $tokens = preg_split('~[\s=,]+~', trim($line), -1, PREG_SPLIT_NO_EMPTY);
            for ($i = 0; $i + 1 < count($tokens); $i += 2) {
                $domain = strtolower($tokens[$i]);
                $ip     = $tokens[$i + 1];
                if (!$this->validHost($domain, $ip)) {
                    continue;
                }
                $hosts[$domain] = $ip;
                $added++;
            }
        }
        if ($added === 0) {
            $this->send(
                $this->input['chat'],
                "@{$this->input['username']} " . $this->i18n('invalid hosts'),
                $this->input['message_id'],
            );
            $this->xtlshosts();
            return;
        }
        ksort($hosts);
        $pac['hosts'] = $hosts;
        $this->setPacConf($pac);
        // сбрасываем поиск, чтобы новый host был виден сразу
        $this->listFilterSet('hosts', '');
        $this->xtlshosts();
    }

    public function validHost(string $domain, string $ip): bool
    {
        if ($domain === '' || strlen($domain) > 255) {
            return false;
        }
        if (!preg_match('~^[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?)*$~i', $domain)) {
            return false;
        }
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    public function hostsDelete($i, $page = 0)
    {
        $pac   = $this->getPacConf();
        // ключи берём у отфильтрованного списка: индекс пришёл из экрана со включённым поиском
        $hosts = $this->listFilterApply((array) ($pac['hosts'] ?? []), $this->listFilter('hosts'), true, true);
        $keys  = array_keys($hosts);
        if (isset($keys[$i])) {
            unset($pac['hosts'][$keys[$i]]);
            $this->setPacConf($pac);
        }
        $this->xtlshosts($page);
    }

    public function hostsClear()
    {
        $pac = $this->getPacConf();
        unset($pac['hosts']);
        $this->setPacConf($pac);
        $this->xtlshosts();
    }

    public function xtlsrulesset($page = 0)
    {
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('routes') . ' -> rulesset list';

        [$data, $tmp] = $this->listPac('rulessetlist', $page, 'xtlsrulesset', 1);
        $text = array_merge($text, $tmp ?: []);
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function listPac($type, $page, $menu, $basename = false)
    {
        $text   = [];
        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => "/include $type",
            ],
        ];
        // поиск по вхождению фразы: фильтруем ДО постраничности, тогда индексы в кнопках
        // (/change<type> N) совпадают с тем, что видит пользователь
        $pacConf    = $this->getPacConf();
        $filter     = $this->listFilter($type);
        $domains    = $this->listFilterApply($pacConf[$type] ?? [], $filter);
        // [id => ссылка] включённых внешних узлов: подпись пункта и пометка «узел пропал»
        $extById    = $this->extProfilesById($pacConf);
        $data[]     = $this->listSearchRow($type, count($domains));
        if (!empty($domains)) {
            $all     = (int) ceil(count($domains) / $this->limit);
            $page    = min($page, $all - 1);
            $page    = $page < 0 ? $all - 1 : $page;
            $domains = array_slice($domains, $page * $this->limit, $this->limit, true);
            $i = 0;
            foreach ($domains as $k => $v) {
                if ($type == 'rulessetlist') {
                    $text[] = "<blockquote><code>$k</code></blockquote>";
                }
                $name = in_array($type, ['rulessetlist', 'packagelist', 'processlist', 'subnetlist', 'externaloutbounds']) ? $k : idn_to_utf8($k);
                if ($type == 'externaloutbounds') {
                    $text[] = '<blockquote><code>' . htmlspecialchars($k) . '</code></blockquote>';
                    $name   = $this->hopText($k);
                }
                // в этих списках пункт может ходить через выбранный внешний аутбаунд
                if (is_string($v) && in_array($type, ['includelist', 'subnetlist', 'processlist', 'packagelist'], true)) {
                    $name = $this->i18n('via') . ' ' . $this->listTargetName($v, $extById) . ': ' . $name;
                }
                // server routes: у пункта свой outbound (выкл/как маршрут сервера/warp/профиль)
                $state = $this->i18n($v ? 'on' : 'off');
                if ($type === 'warplist') {
                    $state = $this->warpTargetName($v, $extById);
                }
                $data[] = [
                    [
                        'text'          => $state . ' ' . ($basename ? basename($k) . ' ' : '') . $name,
                        'callback_data' => "/change$type " . ($i + $page * $this->limit) . " $page",
                    ],
                    [
                        'text'          => 'delete',
                        'callback_data' => "/delete$type " . ($i + $page * $this->limit) . " $page",
                    ],
                ];
                $i++;
            }
            if ($all > 1) {
                $data[] = [
                    [
                        'text'          => '<<',
                        'callback_data' => "/$menu " . ($page - 1 >= 0 ? $page - 1 : $all - 1),
                    ],
                    [
                        'text'          => ($page + 1) . '/' . $all,
                        'callback_data' => "/$menu $page",
                    ],
                    [
                        'text'          => '>>',
                        'callback_data' => "/$menu " . ($page < $all - 1 ? $page + 1 : 0),
                    ],
                ];
            }
            $data[] = [
                [
                    'text'          => $this->i18n('delete all'),
                    'callback_data' => "/deleteAll $type",
                ],
                [
                    'text'          => $this->i18n('export'),
                    'callback_data' => "/exportList $type",
                ],
                [
                    'text'          => $this->i18n('import'),
                    'callback_data' => "/importList $type",
                ],
            ];
        } else {
            $data[] = [
                [
                    'text'          => $this->i18n('import'),
                    'callback_data' => "/importList $type",
                ],
            ];
        }
        return [$data, $text];
    }

    public function listPacChange($type, $action, $key, $page = 0)
    {
        $conf = $this->getPacConf();
        // индекс в callback'е посчитан по отфильтрованному списку — фильтруем так же,
        // иначе при активном поиске правка/удаление попадали в чужой элемент
        $list = $this->listFilterApply((array) ($conf[$type] ?? []), $this->listFilter($type));
        $i = 0;
        foreach ($list as $k => $v) {
            if ($key == $i) {
                switch ($action) {
                    case 'change':
                        // списки с маршрутизацией: off -> основной -> внешние узлы (id) -> off
                        $ids = array_keys($this->extProfilesById($conf));
                        if ($type === 'warplist') {
                            $conf[$type][$k] = $this->nextWarpTarget($v, $ids);
                        } else {
                            $conf[$type][$k] = in_array($type, ['includelist', 'subnetlist', 'processlist', 'packagelist'], true)
                                ? $this->nextListTarget($v, $ids)
                                : !$v;
                        }
                        break;
                    case 'delete':
                        unset($conf[$type][$k]);
                        break;
                }
                break;
            }
            $i++;
        }
        $this->setPacConf($conf);
        $this->backXtlsList($type, $page);
    }

    public function pacZapret()
    {
        $conf = $this->getPacConf();
        $conf['zapret'] = !$conf['zapret'];
        $this->setPacConf($conf);
        $this->menu('pac');
    }

    public function pacUpdate($import = '')
    {
        exec("php updatepac.php start {$this->input['chat']} {$this->input['message_id']} {$this->input['callback_id']} $import > /dev/null &");
    }

    public function getSSConfig()
    {
        return json_decode(file_get_contents('/config/ssserver.json'), true);
    }

    public function getSSLocalConfig()
    {
        return json_decode(file_get_contents('/config/sslocal.json'), true);
    }

    public function menuSS()
    {
        $hash    = $this->getHashBot();
        $domain  = $this->getDomain();
        $ss      = $this->getSSConfig();
        $p       = $this->getPorts();
        $v2ray   = !empty($ss['plugin']) ? 'ON' : 'OFF';
        $port    = !empty($ss['plugin']) ? 443 : $p['ss']['port'];
        $options = !empty($ss['plugin']) ? "tls;fast-open;path=/v2ray$hash;host=$domain" : "path=/v2ray$hash;host=$domain";

        $text = "Menu -> ShadowSocks";
        $data[] = [
            [
                'text'          => $this->i18n('change password'),
                'callback_data' => "/sspswd",
            ],
        ];
        $ss_link = preg_replace('~==~', '', 'ss://' . base64_encode("{$ss['method']}:{$ss['password']}")) . "@$domain:$port" . (!empty($ss['plugin']) ? '?plugin=' . urlencode("v2ray-plugin;path=/v2ray$hash;host=$domain;tls") : '');
        $text .= "\n\n<code>$ss_link</code>\n";
        $text .= "\n\npassword: <span class='tg-spoiler'>{$ss['password']}</span>";
        $text .= "\n\nserver: <code>$domain:$port</code>";
        $text .= "\n\nmethod: <code>{$ss['method']}</code>";
        $text .= "\n\nnameserver: <code>10.10.0.5</code>";
        if ($ss['plugin']) {
            $text .= "\n\nplugin: <code>v2ray-plugin</code>";
            $text .= "\n\nv2ray options: <code>$options</code>";
        }
        $data[] = [
            [
                'text'          => "v2ray: $v2ray",
                'callback_data' => "/v2ray",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('show QR'),
                'callback_data' => "/qrSS",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        return [
            'text' => $text,
            'data' => $data,
        ];
    }

    public function i18n(string $menu): string
    {
        // ключа может не быть (см. i18n.override.php) — тогда показываем сам ключ
        return ($this->i18n[$menu][$this->language] ?? '') ?: $menu;
    }

    public function changeWG($i)
    {
        $i = (int) $i;
        if ($i !== 1) {
            $i = 0;
        }
        $c = $this->getPacConf();
        $c['wg_instance'] = $i;
        $this->setPacConf($c);
        $this->menu('wg', 0);
    }

    public function alignColumns(array $columns): string
    {
        // Находим максимальную длину для каждого столбца
        $columnLengths = [];
        foreach ($columns as $column) {
            $maxLength = 0;
            foreach ($column as $cell) {
                $len = mb_strlen($cell, 'UTF-8');
                $maxLength = max($maxLength, $len);
            }
            $columnLengths[] = $maxLength;
        }

        // Получаем количество строк из первого столбца
        $rowCount = count($columns[0]);
        $columnCount = count($columns);

        // Формируем строки с выравниванием
        $result = [];
        for ($row = 0; $row < $rowCount; $row++) {
            $line = '';
            for ($col = 0; $col < $columnCount; $col++) {
                $cell = $columns[$col][$row];
                $padding = str_repeat(' ', $columnLengths[$col] - mb_strlen($cell, 'UTF-8'));
                $line .= $cell . $padding;

                // Добавляем разделитель между столбцами, кроме последнего
                if ($col < $columnCount - 1) {
                    $line .= '  '; // Два пробела между столбцами
                }
            }
            $result[] = $line;
        }

        return implode("\n", $result);
    }

    public function dnsttDomain()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter domain",
            $this->input['message_id'],
            reply: 'enter domain',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setdnsttDomain',
            'args'          => [],
        ];
    }

    public function dnsttPassword()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter password",
            $this->input['message_id'],
            reply: 'enter password',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setdnsttPassword',
            'args'          => [],
        ];
    }

    public function setdnsttPassword($text)
    {
        $c = $this->getPacConf();
        if ($text) {
            $c['dnsttPassword'] = $text;
        } else {
            unset($c['dnsttPassword']);
        }
        $this->setPacConf($c);
        $this->dnsttStart();
        $this->dnstt();
    }

    public function setdnsttDomain($text)
    {
        $c = $this->getPacConf();
        if ($text) {
            $c['dnsttDomain'] = $text;
        } else {
            unset($c['dnsttDomain']);
        }
        $this->setPacConf($c);
        $this->dnsttStart();
        $this->dnstt();
    }

    public function dnsttStart()
    {
        $c = $this->getPacConf();
        $this->dockerExec('pkill dnstt', 'dnstt');
        if (!empty($c['dnsttDomain']) && !empty($c['dnsttPassword'])) {
            $this->dockerExec("adduser -D -s /bin/sh vpnbot", 'dnstt');
            $this->dockerExec("echo 'vpnbot:{$c['dnsttPassword']}' | chpasswd", 'dnstt');
            if (!file_exists('/config/dnstt/server.key')) {
                $this->dockerExec("dnstt-server -gen-key -privkey-file /dnstt/server.key -pubkey-file /dnstt/server.pub", 'dnstt');
            }
            $this->dockerExec("dnstt-server -udp :53 -privkey-file /dnstt/server.key {$c['dnsttDomain']} 127.0.0.1:22", 'dnstt', false);
        }
    }

    public function dnsttDownload()
    {
        $this->sendFile($this->input['from'], curl_file_create('/config/dnstt/server.pub'));
    }

    public function showdnstt()
    {
        $c = $this->getPacConf();
        $c['showdnstt'] = empty($c['showdnstt']);
        $this->setPacConf($c);
        $this->dnstt();
    }

    public function dnstt()
    {
        $c      = $this->getPacConf();
        $pubkey = file_get_contents('/config/dnstt/server.pub');
        $text[] = "dnstt";
        if (!empty($c['dnsttDomain']) && !empty($c['dnsttPassword'])) {
            $text[] = "<pre>set the NS record for {$c['dnsttDomain']}: tns.{$c['domain']}\nset A record for tns.{$c['domain']}: {$this->ip}</pre>";
            $text[] = "account: <code>vpnbot:{$c['dnsttPassword']}</code>";
            $text[] = "server name: <code>{$c['dnsttDomain']}</code>";
            $text[] = "public key: <code>$pubkey</code>";
            $data[] = [
                [
                    'text'          => $this->i18n('download pubkey'),
                    'callback_data' => "/dnsttDownload",
                ],
            ];
        } else {
            $text[] = "set subdomain and password";
        }

        $data[] = [
            [
                'text'          => $this->i18n('set subdomain'),
                'callback_data' => "/dnsttDomain",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('set password'),
                'callback_data' => "/dnsttPassword",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        if (!empty($this->input['callback_id'])) {
            $this->update(
                $this->input['chat'],
                $this->input['message_id'],
                implode("\n", $text),
                $data ?: false,
            );
        } else {
            $this->send(
                $this->input['chat'],
                implode("\n", $text),
                $this->input['message_id'],
                $data ?: false,
            );
        }
    }

    public function getPorts()
    {
        $f = '/docker/compose';
        $c =  yaml_parse_file($f);
        $r = [];
        foreach ($this->ports as $k => $v) {
            $r[$k] = [
                'port'   => !empty($c['services'][$k]['ports']) ? explode(':', $c['services'][$k]['ports'][0])[0] : explode('/', $v)[0],
                'enable' => !empty($c['services'][$k]['ports']),
            ];
        }
        return $r;
    }

    // ── метрики сервера для главного меню ───────────────────────────────────────
    // /proc в контейнере не виртуализируется (нет lxcfs), поэтому cpu/ram/io — хостовые.
    // Диск считаем по bind-монтированию каталога проекта (/app) — это ФС хоста, не overlay.

    public function sizeHuman(float $bytes, int $precision = 1): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $bytes = max(0, $bytes);
        $i     = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }
        return round($bytes, $i > 1 ? $precision : 0) . $units[$i];
    }

    // счётчики cpu из /proc/stat: [всего jiffies, простой (idle+iowait), iowait]
    protected function cpuStat(): array
    {
        $lines = @file('/proc/stat', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $line  = is_array($lines) ? (string) ($lines[0] ?? '') : '';
        if (!preg_match('~^cpu\s+([\d\s]+)$~', trim($line), $m)) {
            return [0, 0, 0];
        }
        $v = array_map('intval', preg_split('~\s+~', trim($m[1])));
        return [
            array_sum(array_slice($v, 0, 8)),
            (int) (($v[3] ?? 0) + ($v[4] ?? 0)),
            (int) ($v[4] ?? 0),
        ];
    }

    // счётчики дисков из /proc/diskstats: суммы по целым дискам (без партиций, dm и loop)
    protected function diskStat(): array
    {
        $r     = ['sectors' => 0, 'ticks' => 0, 'devices' => 0];
        $lines = @file('/proc/diskstats', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (!preg_match('~^\s*\d+\s+\d+\s+(\S+)\s+(.+)$~', $line, $m)) {
                continue;
            }
            if (!preg_match('~^(?:sd[a-z]+|hd[a-z]+|vd[a-z]+|xvd[a-z]+|nvme\d+n\d+|mmcblk\d+)$~', $m[1])) {
                continue;
            }
            $f = preg_split('~\s+~', trim($m[2]));
            $r['sectors'] += (int) ($f[2] ?? 0) + (int) ($f[6] ?? 0); // прочитано + записано (сектор = 512 Б)
            $r['ticks']   += (int) ($f[9] ?? 0);                      // мс, которые диск был занят
            $r['devices']++;
        }
        return $r;
    }

    // замер cpu/ram/disk/io; результат кэшируется на $ttl секунд, чтобы не тратить
    // 0.3 с на окно измерения при каждом нажатии кнопки
    public function serverMetrics(int $ttl = 10): array
    {
        $cache = '/tmp/metrics.json';
        $m     = json_decode((string) @file_get_contents($cache), true);
        if (is_array($m) && !empty($m['ts']) && !empty($m['crit']) && time() - (int) $m['ts'] <= $ttl) {
            return $m;
        }

        $t0 = hrtime(true);
        $c1 = $this->cpuStat();
        $d1 = $this->diskStat();
        usleep(300000);
        $c2 = $this->cpuStat();
        $d2 = $this->diskStat();
        $el = max(0.05, (hrtime(true) - $t0) / 1e9);

        $jiffies = $c2[0] - $c1[0];
        $cpu     = $jiffies > 0 ? (int) max(0, min(100, round(100 * (1 - ($c2[1] - $c1[1]) / $jiffies)))) : 0;
        $iowait  = $jiffies > 0 ? (int) max(0, min(100, round(100 * ($c2[2] - $c1[2]) / $jiffies))) : 0;

        $mbs  = max(0, $d2['sectors'] - $d1['sectors']) * 512 / 1048576 / $el;
        $util = $d2['devices'] > 0
            ? (int) max(0, min(100, round(100 * ($d2['ticks'] - $d1['ticks']) / ($el * 1000) / $d2['devices'])))
            : 0;

        $mem   = [];
        $lines = @file('/proc/meminfo', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (preg_match('~^(MemTotal|MemAvailable|MemFree):\s+(\d+)~i', $line, $mm)) {
                $mem[strtolower($mm[1])] = (int) $mm[2] * 1024;
            }
        }
        $ramTotal = (int) ($mem['memtotal'] ?? 0);
        $ramFree  = (int) ($mem['memavailable'] ?? ($mem['memfree'] ?? 0));
        $ram      = $ramTotal > 0 ? (int) max(0, min(100, round(100 * (1 - $ramFree / $ramTotal)))) : 0;

        $path = '/';
        foreach (['/app', '/docker', '/'] as $p) {
            if ((float) @disk_total_space($p) > 0) {
                $path = $p;
                break;
            }
        }
        $diskTotal = (float) @disk_total_space($path);
        $diskFree  = (float) @disk_free_space($path);
        $disk      = $diskTotal > 0 ? (int) max(0, min(100, round(100 * (1 - $diskFree / $diskTotal)))) : 0;

        $load = explode(' ', trim((string) @file_get_contents('/proc/loadavg')));

        $m = [
            'ts'        => time(),
            'cpu'       => $cpu,
            'ram'       => $ram,
            'ramUsed'   => max(0, $ramTotal - $ramFree),
            'ramTotal'  => $ramTotal,
            'disk'      => $disk,
            'diskFree'  => $diskFree,
            'diskTotal' => $diskTotal,
            'io'        => round($mbs, 1),
            'ioUtil'    => $util,
            'load'      => (float) str_replace(',', '.', (string) ($load[0] ?? 0)),
            // критично: cpu/ram/диск заняты на 90%+, диск занят на 90%+ времени, iowait 30%+
            'crit'      => [
                'cpu'  => $cpu >= 90,
                'ram'  => $ramTotal > 0 && $ram >= 90,
                'disk' => $diskTotal > 0 && $disk >= 90,
                'io'   => $util >= 90 || $iowait >= 30,
            ],
        ];
        @file_put_contents($cache, json_encode($m));
        return $m;
    }

    // блок метрик для главного меню: 🟢 норма, 🔴 критично (цветного текста в Telegram нет)
    public function metricsBlock(): string
    {
        $m    = $this->serverMetrics();
        // нечего показывать (нет /proc или не смогли посчитать) — блока не будет
        if (empty($m['ramTotal']) && empty($m['diskTotal']) && empty($m['cpu'])) {
            return '';
        }
        $icon = fn(string $k) => $this->i18n($m['crit'][$k] ? 'off' : 'on');
        $text = $this->alignColumns([
            [
                $icon('cpu') . ' cpu',
                $icon('ram') . ' ram',
                $icon('disk') . ' disk',
                $icon('io') . ' io',
            ],
            [
                $m['cpu'] . '%',
                $m['ram'] . '%',
                $m['disk'] . '%',
                $m['io'] . ' MB/s',
            ],
            [
                'load ' . $m['load'],
                $this->sizeHuman($m['ramUsed']) . '/' . $this->sizeHuman($m['ramTotal']),
                $this->sizeHuman($m['diskFree']) . ' free',
                $m['ioUtil'] . '% util',
            ],
        ]);
        // хвостовые пробелы выравнивания в <code> не нужны
        return implode("\n", array_map('rtrim', explode("\n", $text)));
    }

    // ---- виджет нагрузки (Telegram HTML widgets, Bot API 10.4) ----
    // html виджета фиксируется при отправке и не меняется; cron меняет только состояние
    // (chat_data), по нему скрипт внутри виджета перерисовывает значения

    public function metricsWidgetHtml(): string
    {
        static $html = null;
        // пустой файл не кэшируем: на первом запуске app/widgets мог ещё не приехать
        if ($html === null || $html === '') {
            $html = (string) @file_get_contents(__DIR__ . '/widgets/metrics.html');
        }
        return $html;
    }

    // состояние виджета: chat_data ограничен 1024 байтами
    public function metricsWidgetState(array $m): string
    {
        return (string) json_encode([
            'ts'   => (int) ($m['ts'] ?? time()),
            'cpu'  => (int) ($m['cpu'] ?? 0),
            'ram'  => (int) ($m['ram'] ?? 0),
            'disk' => (int) ($m['disk'] ?? 0),
            'io'   => (float) ($m['io'] ?? 0),
            'util' => (int) ($m['ioUtil'] ?? 0),
            'load' => (float) ($m['load'] ?? 0),
            'mu'   => $this->sizeHuman((float) ($m['ramUsed'] ?? 0)),
            'mt'   => $this->sizeHuman((float) ($m['ramTotal'] ?? 0)),
            'df'   => $this->sizeHuman((float) ($m['diskFree'] ?? 0)),
            'crit' => [
                'cpu'  => !empty($m['crit']['cpu']),
                'ram'  => !empty($m['crit']['ram']),
                'disk' => !empty($m['crit']['disk']),
                'io'   => !empty($m['crit']['io']),
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // отправка виджета в чат админа: id сообщения храним в pac, чтобы cron его обновлял
    public function sendMetricsWidget(bool $force = false): bool
    {
        $conf = $this->getPacConf();
        // widget_metrics_fail — время, раньше которого не пробуем: локальный bot api может не
        // знать sendWidget (виджеты появились в Bot API 10.4), и долбить его каждые 10 с незачем.
        // $force = ручной /start: пробуем сразу, даже если пауза ещё не вышла
        if (!$force && (int) ($conf['widget_metrics_fail'] ?? 0) > time()) {
            return false;
        }
        $html = $this->metricsWidgetHtml();
        if ($html === '') {
            return false;
        }
        require __DIR__ . '/config.php';
        $chat = (int) ($c['admin'][0] ?? 0);
        if ($chat === 0) {
            return false;
        }
        // прошлый виджет удаляем только после успешной отправки нового: иначе неудачный
        // рестарт оставил бы чат вообще без виджета (а старый показывал бы замершие значения)
        $old = (int) ($conf['widget_metrics'] ?? 0);
        $m   = $this->serverMetrics(0);
        // нечего показывать (нет /proc, не смогли посчитать) — как и metricsBlock(), виджет не шлём
        if (empty($m['ramTotal']) && empty($m['diskTotal']) && empty($m['cpu'])) {
            return false;
        }
        $r  = $this->sendWidget($chat, $html, $this->i18n('server load'), $this->metricsWidgetState($m));
        $id = (int) ($r['result']['message_id'] ?? 0);
        if ($id > 0) {
            if ($old > 0 && $old !== $id) {
                $this->delete($chat, $old);
            }
            $this->patchPacConf(['widget_metrics' => $id, 'widget_metrics_fail' => null, 'widget_metrics_error' => null]);
            return true;
        }
        $this->patchPacConf([
            'widget_metrics_fail'  => time() + $this->widgetRetryDelay($r),
            'widget_metrics_error' => $this->widgetErrorText($r),
        ]);
        return false;
    }

    // пауза перед следующей попыткой: сеть/флуд/5xx — минута, остальное — час. Час же и для
    // INPUT_MEDIA_WIDGET_NOT_ALLOWED: телеграм выключил html-виджеты у всех 13.11.2026
    // (RCE в песочнице, t.me/tdlib_bot_api/issues/947), даты возврата нет — бот сам подхватит
    // фичу в течение часа после того, как её включат обратно
    protected function widgetRetryDelay(?array $r): int
    {
        if ($r === null) {
            return 60;
        }
        $code = (int) ($r['error_code'] ?? 0);
        $d    = strtolower((string) ($r['description'] ?? ''));
        if ($code >= 500 || strpos($d, 'too many requests') !== false || strpos($d, 'retry after') !== false) {
            return 60;
        }
        return 3600;
    }

    // текст ошибки api для pac/меню: без него причина отказа видна только в logs/requests_error
    protected function widgetErrorText(?array $r): string
    {
        if ($r === null) {
            return 'network error';
        }
        $d = trim((string) ($r['description'] ?? ''));
        return mb_substr($d !== '' ? $d : 'unknown error', 0, 200);
    }

    // вызов из крона (раз в 10 с): свежий замер -> editMessageWidgetData
    public function updateMetricsWidget(): void
    {
        $conf = $this->getPacConf();
        $id   = (int) ($conf['widget_metrics'] ?? 0);
        // виджета нет (не отправился при старте или сообщение удалили) — пробуем отправить заново
        if ($id <= 0) {
            $this->sendMetricsWidget();
            return;
        }
        require __DIR__ . '/config.php';
        $chat = (int) ($c['admin'][0] ?? 0);
        if ($chat === 0) {
            return;
        }
        $r = $this->editWidgetData($chat, $id, $this->metricsWidgetState($this->serverMetrics()));
        // сеть/таймаут: id не трогаем, повторим в следующем цикле
        if ($r === null) {
            return;
        }
        if (empty($r['ok'])) {
            $d     = (string) ($r['description'] ?? '');
            // сообщение удалили вручную — id снимаем, виджет переотправится в следующем цикле;
            // остальные ошибки (chat not found, нет прав, старый api) не должны превращаться
            // в спам виджетами, поэтому там ещё и пауза
            $gone  = stripos($d, 'message to edit not found') !== false
                || stripos($d, 'message not found') !== false
                || stripos($d, 'message_id_invalid') !== false;
            $patch = ['widget_metrics' => null];
            if ($gone) {
                $patch['widget_metrics_error'] = null;
            } else {
                $patch['widget_metrics_fail']  = time() + $this->widgetRetryDelay($r);
                $patch['widget_metrics_error'] = $this->widgetErrorText($r);
            }
            $this->patchPacConf($patch);
        }
    }

    public function menu($type = false, $arg = false, $return = false)
    {
        $conf   = $this->getPacConf();
        $main   = [];
        if ($type == false) {
            // наличие обновления берём из того же источника, что и уведомление (checkVersion
            // пишет номер версии в pac) — rev-list HEAD..@{u} показывал устаревшее состояние
            // и молчал на detached HEAD/без upstream
            $update = (string) ($conf['updversion'] ?? '');
            $branch = exec('git -C / rev-parse --abbrev-ref HEAD');
            $backup = array_filter(explode('/', $conf['backup'] ?? ''));
            if (!empty($backup)) {
                if (!empty(strtotime($backup[0])) && !empty(strtotime($backup[1]))) {
                    $backup = "{$backup[0]} start / {$backup[1]} period";
                } else {
                    $backup = "{$conf['backup']} - wrong format";
                }
            }
            $cron   = $this->dontshowcron ? '' : $this->i18n($this->dockerExecOut("pgrep -f '[c]ron.php'", 'service') ? 'on' : 'off') . ' cron';
            $main[] = 'v' . getenv('VER') . " $branch" . ($update !== '' ? " (have updates: $update)" : '');
            // блок метрик (виджет нагрузки) и кнопки checks / chat перенесены в Settings (configMenu)

            if (!empty($conf['domain'])) {
                $oc     = $this->getHashSubdomain('oc');
                $np     = $this->getHashSubdomain('np');
                if (!empty($conf['domain'])) {
                    $ssl_expiry = $this->expireCert();
                    $certs      = $this->domainsCert() ?: [];

                    $main[] = "<blockquote>";
                    $main[] = "Domains:";
                    $main[] = $conf['domain'] . (in_array($conf['domain'], $certs) ? ' (ssl: ' . date('Y-m-d H:i:s', $ssl_expiry) . ')' : '');
                    if (!empty($np)) {
                        $main[] = 'naive ' . "$np.{$conf['domain']}" . (in_array("$np.{$conf['domain']}", $certs) ? ' (ssl: ' . date('Y-m-d H:i:s', $ssl_expiry) . ')' : '');
                    }
                    if (!empty($oc)) {
                        $main[] = 'openconnect ' . "$oc.{$conf['domain']}" . (in_array("$oc.{$conf['domain']}", $certs) ? ' (ssl: ' . date('Y-m-d H:i:s', $ssl_expiry) . ')' : '');
                    }
                    if (!empty($conf['adguardkey'])) {
                        $main[] = "{$conf['adguardkey']}.{$conf['domain']}" . (in_array("{$conf['adguardkey']}.{$conf['domain']}", $certs) ? ' (ssl: ' . date('Y-m-d H:i:s', $ssl_expiry) . ')' : '') . ' adguard DOT';
                    }
                    $main[] = "</blockquote>";
                } else {
                    $main[] = $this->i18n('domain explain');
                }
            }

            $ports  = $this->getPorts();
            $main[] = '<code>';
            $main[] = $this->alignColumns([
                [
                    $this->i18n($this->dockerExecOut(!empty($this->getPacConf()['amnezia']) ? 'awg' : 'wg', 'wg') ? 'on' : 'off') . ' ' . $this->i18n(!empty($this->getPacConf()['amnezia']) ? 'amnezia' : 'wg_title'),
                    $this->i18n($this->dockerExecOut(!empty($this->getPacConf()['wg1_amnezia']) ? 'awg' : 'wg', 'wg1') ? 'on' : 'off') . ' ' . $this->i18n(!empty($this->getPacConf()['wg1_amnezia']) ? 'amnezia' : 'wg_title'),
                    $this->i18n($this->dockerExecOut('pgrep xray', 'xr') ? 'on' : 'off') . ' ' . $this->i18n('xray'),
                    $this->i18n($this->dockerExecOut('pgrep caddy', 'np') ? 'on' : 'off') . ' ' . $this->i18n('naive'),
                    $this->i18n($this->dockerExecOut('pgrep ocserv', 'oc') ? 'on' : 'off') . ' ' . $this->i18n('ocserv'),
                    $this->i18n($this->dockerExecOut('pgrep hysteria', 'hy') ? 'on' : 'off') . ' ' . $this->i18n('hysteria'),
                    $this->i18n($this->dockerExecOut('pgrep -x telemt', 'tg') ? 'on' : 'off') . ' ' . $this->i18n('mtproto'),
                    $this->i18n(exec("JSON=1 timeout 2 dnslookup google.com ad") ? 'on' : 'off') . ' ' . $this->i18n('ad_title'),
                    $this->i18n($this->dockerExecOut('pgrep ssserver', 'ss') ? 'on' : 'off') . ' ' . $this->i18n('sh_title'),
                    $this->i18n($this->dockerExecOut('pgrep dnstt', 'dnstt') ? 'on' : 'off') . ' ' . $this->i18n('dnstt'),
                    $this->i18n($this->warpStatus()) . ' ' . $this->i18n('warp'),
                    $this->i18n($this->turnStatus() == 'on' ? 'on' : 'off') . ' turn',
                    $this->i18n($this->callStatus() > 0 ? 'on' : 'off') . ' call',
                ],
                [
                    $this->i18n($ports['wg']['enable'] ? 'on' : 'off') . ($ports['wg']['enable'] ? ' ' . $ports['wg']['port'] : 'port unavailable'),
                    $this->i18n($ports['wg1']['enable'] ? 'on' : 'off') . ($ports['wg1']['enable'] ? ' ' . $ports['wg1']['port'] : 'port unavailable'),
                    $this->i18n('on') . ' 443',
                    $this->i18n('on') . ' 443',
                    $this->i18n('on') . ' 443',
                    $this->i18n($ports['hy']['enable'] ? 'on' : 'off') . ($ports['hy']['enable'] ? ' ' . $ports['hy']['port'] : 'port unavailable'),
                    $this->i18n($ports['tg']['enable'] ? 'on' : 'off') . ($ports['tg']['enable'] ? ' ' . $ports['tg']['port'] : 'port unavailable'),
                    $this->i18n($ports['ad']['enable'] ? 'on' : 'off') . ($ports['ad']['enable'] ? ' ' . $ports['ad']['port'] : 'port unavailable'),
                    $this->i18n($ports['ss']['enable'] ? 'on' : 'off') . ($ports['ss']['enable'] ? ' ' . $ports['ss']['port'] : 'port unavailable'),
                    $this->i18n($ports['dnstt']['enable'] ? 'on' : 'off') . ($ports['dnstt']['enable'] ? ' ' . $ports['dnstt']['port'] : 'port unavailable'),
                    '',
                    $this->i18n($ports['turn']['enable'] ? 'on' : 'off') . ($ports['turn']['enable'] ? ' ' . $ports['turn']['port'] : 'port unavailable'),
                    '',
                ],
            ]);
            $main[] = '';
            $main[] = $this->alignColumns([
                [
                    $this->i18n($backup ? 'on' : 'off') . ' autobackup',
                    $this->i18n(!empty($conf['autoupdate']) ? 'on' : 'off') . ' autoupdate',
                    $this->i18n(!empty($conf['autoscan']) ? 'on' : 'off') . ' autoscan',
                ],
                [
                    $this->i18n(!empty($conf['autodeny']) ? 'on' : 'off') . ' autoblock' . (!empty($conf['deny']) ? ': ' . count($conf['deny']) : ''),
                    $this->i18n(!empty($conf['reset_monthly']) ? 'on' : 'off') . ' autoreset',
                    $cron,
                ],
            ]);
            $main[] = '</code>';

        }
        $menu   = [
            'main' => [
                'text' => implode("\n", $main ?: []),
                'data' => array_merge(
                    [
                        [
                            [
                                'text'          => $this->i18n(!empty($this->getPacConf()['amnezia']) ? 'amnezia' : 'wg_title'),
                                'callback_data' => "/changeWG 0",
                            ],
                            [
                                'text'          => $this->i18n(!empty($this->getPacConf()['wg1_amnezia']) ? 'amnezia' : 'wg_title'),
                                'callback_data' => "/changeWG 1",
                            ],
                        ],
                        [
                            [
                                'text'          => $this->i18n('xray'),
                                'callback_data' => "/xray",
                            ],
                            [
                                'text'          => $this->i18n('naive'),
                                'callback_data' => "/menu naive",
                            ],
                        ],
                        [
                            [
                                'text'          => $this->i18n('ocserv'),
                                'callback_data' => "/menu oc",
                            ],
                            [
                                'text'          => $this->i18n('mtproto'),
                                'callback_data' => "/mtproto",
                            ],
                        ],
                        [
                            [
                                'text'          => $this->i18n('ad_title'),
                                'callback_data' => "/menu adguard",
                            ],
                            [
                                'text'          => $this->i18n('Hysteria'),
                                'callback_data' => "/menu hy",
                            ],
                        ],
                        [
                            [
                                'text'          => $this->i18n('sh_title'),
                                'callback_data' => "/menu ss",
                            ],
                            [
                                'text'          => $this->i18n('pac') . ' (' . count((array) ($conf['includelist'] ?? [])) . ')',
                                'callback_data' => "/pacMenu 0",
                            ],
                        ],
                    ],
                    [
                        [
                            [
                                'text'          => $this->i18n('DNSTT'),
                                'callback_data' => "/dnstt",
                            ],
                            [
                                'text'          => $this->i18n('warp'),
                                'callback_data' => "/warp",
                            ],
                        ],
                    ],
                    [
                        [
                            [
                                'text'          => $this->i18n('turn'),
                                'callback_data' => "/turn",
                            ],
                            [
                                'text'          => $this->i18n('call'),
                                'callback_data' => "/call",
                            ],
                        ],
                    ],
                    // Settings — последней строкой на всю ширину; checks / chat внутри него
                    [
                        [
                            [
                                'text'          => $this->i18n('config'),
                                'callback_data' => "/menu config",
                            ],
                        ],
                    ],
                )
            ],
            'wg'           => $type == 'wg'      ? $this->statusWg($arg)                   : false,
            'client'       => $type == 'client'  ? $this->getClient(...explode('_', $arg)) : false,
            'addpeer'      => $type == 'addpeer' ? $this->addWg(...explode('_', $arg))     : false,
            'pac'          => $type == 'pac'     ? $this->pacMenu((int) $arg)              : false,
            'adguard'      => $type == 'adguard' ? $this->adguardMenu()                    : false,
            'config'       => $type == 'config'  ? $this->configMenu()                     : false,
            'ss'           => $type == 'ss'      ? $this->menuSS()                         : false,
            'lang'         => $type == 'lang'    ? $this->menuLang()                       : false,
            'oc'           => $type == 'oc'      ? $this->ocMenu()                         : false,
            'naive'        => $type == 'naive'   ? $this->naiveMenu()                      : false,
            'hy'           => $type == 'hy'      ? $this->hysteriaMenu()                   : false,
            'turn'         => $type == 'turn'    ? $this->turnMenu()                       : false,
            'call'         => $type == 'call'    ? $this->callMenu()                       : false,
            'mirror'       => $type == 'mirror'  ? $this->mirrorMenu()                     : false,
            'update'       => $type == 'update'  ? $this->updatebot()                      : false,
        ];

        $text = $menu[$type ?: 'main' ]['text'];
        $data = $menu[$type ?: 'main' ]['data'];

        if (empty($type) && $update) {
            $b = exec('git -C / rev-parse --abbrev-ref HEAD');
            array_unshift($data, [
                [
                    'text'    => 'changelog',
                    'web_app' => ['url' => "https://raw.githubusercontent.com/mercurykd/vpnbot/$b/version"],
                ],
                [
                    'text'          => $this->i18n('update bot'),
                    'callback_data' => "/applyupdatebot",
                ],
            ]);
        }

        if ($return) {
            return [$text, $data];
        }

        if (!empty($this->input['callback_id'])) {
            $this->update(
                $this->input['chat'],
                $this->input['message_id'],
                $text,
                $data ?: false,
            );
        } else {
            $this->send(
                $this->input['chat'],
                $text,
                $this->input['message_id'],
                $data ?: false,
            );
        }
    }

    public function switchScanIp()
    {
        $c = $this->getPacConf();
        $c['autoscan'] = $c['autoscan'] ? 0 : 1;
        $this->setPacConf($c);
        $this->ipMenu();
    }

    public function switchBanIp()
    {
        $c = $this->getPacConf();
        $c['autodeny'] = $c['autodeny'] ? 0 : 1;
        $this->setPacConf($c);
        $this->ipMenu();
    }

    public function switchMonthlyStats()
    {
        $c = $this->getPacConf();
        $c['reset_monthly'] = $c['reset_monthly'] ? 0 : 1;
        $this->setPacConf($c);
        $this->xray();
    }

    public function switchIpLimit($limit)
    {
        $limit = explode(':', $limit);
        $c = $this->getPacConf();
        if ((int) $limit[0] <= 0) {
            unset($c['ip_limit']);
            unset($c['ip_count']);
        } else {
            $c['ip_limit'] = (int) $limit[0];
            $c['ip_count'] = (int) $limit[1] ?: 1;
        }
        $this->setPacConf($c);
        $this->xray();
    }

    public function hwidLimit()
    {
        $pac     = $this->getPacConf();
        $enabled = !empty($pac['hwid_limit_enabled']);
        $count   = max(1, (int) (($pac['hwid_device_count'] ?? 0) ?: 1));

        $text[] = 'Settings -> ' . $this->i18n('hwid limit');
        $text[] = $this->i18n('hwid notice');
        $text[] = $this->i18n('hwid limit') . ': ' . ($enabled ? $count : $this->i18n('off'));

        $data[] = [
            [
                'text'          => $this->i18n($enabled ? 'on' : 'off'),
                'callback_data' => '/toggleHwidLimit',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('set hwid devices count') . ': ' . $count,
                'callback_data' => '/setHwidDevices',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => '/xray',
            ],
        ];

        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function toggleHwidLimit($context = null)
    {
        $pac = $this->getPacConf();
        $pac['hwid_limit_enabled'] = !empty($pac['hwid_limit_enabled']) ? 0 : 1;
        if (!empty($pac['hwid_limit_enabled']) && empty($pac['hwid_device_count'])) {
            $pac['hwid_device_count'] = 1;
        }
        $this->setPacConf($pac);
        $this->answer($this->input['callback_id'], $this->i18n('hwid notice'), true);
        if ($context === 'xray') {
            $this->xray();
        } else {
            $this->hwidLimit();
        }
    }

    public function setHwidDevices($context = null)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter hwid devices count",
            $this->input['message_id'],
            reply: 'enter hwid devices count',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'saveHwidDevices',
            'args'          => [$context],
        ];
    }

    public function saveHwidDevices($count, $context = null)
    {
        $count = (int) $count;
        if ($count <= 0) {
            $count = 1;
        }
        $pac = $this->getPacConf();
        $pac['hwid_device_count'] = $count;
        $this->setPacConf($pac);
        $this->send($this->input['chat'], $this->i18n('hwid notice'), $this->input['message_id']);
        if ($context === 'xray') {
            $this->xray();
        } else {
            $this->hwidLimit();
        }
    }

    public function getHwidStorage()
    {
        if (!file_exists($this->hwid)) {
            return [];
        }
        $data = json_decode(file_get_contents($this->hwid), true);
        return is_array($data) ? $data : [];
    }

    public function setHwidStorage(array $storage)
    {
        file_put_contents($this->hwid, json_encode($storage, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function getHwidDevicesByUser($uid)
    {
        $storage = $this->getHwidStorage();
        return $storage[$uid] ?? [];
    }

    public function setHwidDevice($uid, $hwid, array $info)
    {
        $storage = $this->getHwidStorage();
        $storage[$uid][$hwid] = $info;
        $this->setHwidStorage($storage);
    }

    public function deleteHwidDevice($uid, $hwid)
    {
        $storage = $this->getHwidStorage();
        if (isset($storage[$uid][$hwid])) {
            unset($storage[$uid][$hwid]);
            if (empty($storage[$uid])) {
                unset($storage[$uid]);
            }
            $this->setHwidStorage($storage);
        }
    }

    public function deleteHwidUser($uid)
    {
        $storage = $this->getHwidStorage();
        if (isset($storage[$uid])) {
            unset($storage[$uid]);
            $this->setHwidStorage($storage);
        }
    }

    protected function getHwidTokenScope($index)
    {
        return ($this->input['chat'] ?? 'global') . ':' . $index;
    }

    protected function rememberHwidToken($scope, $hwid)
    {
        if (!isset($_SESSION['hwidTokens'])) {
            $_SESSION['hwidTokens'] = [];
        }
        if (!isset($_SESSION['hwidTokens'][$scope])) {
            $_SESSION['hwidTokens'][$scope] = [];
        }
        do {
            try {
                $token = bin2hex(random_bytes(5));
            } catch (\Throwable $e) {
                $token = substr(hash('sha256', $hwid . microtime(true)), 0, 10);
            }
        } while (isset($_SESSION['hwidTokens'][$scope][$token]));

        $_SESSION['hwidTokens'][$scope][$token] = $hwid;

        return $token;
    }

    protected function resolveHwidToken($scope, $token)
    {
        if (isset($_SESSION['hwidTokens'][$scope][$token])) {
            $hwid = $_SESSION['hwidTokens'][$scope][$token];
            unset($_SESSION['hwidTokens'][$scope][$token]);
            return $hwid;
        }

        $decoded = base64_decode($token, true);

        return $decoded !== false ? $decoded : '';
    }

    public function processHwidRequest(array $client)
    {
        $pac = $this->getPacConf();
        if (empty($pac['hwid_limit_enabled']) || !empty($client['hwid_disabled'])) {
            return true;
        }

        $limit = (int) (($client['hwid_limit'] ?? 0) ?: (($pac['hwid_device_count'] ?? 0) ?: 0));
        if ($limit <= 0) {
            return true;
        }

        $devices   = $this->getHwidDevicesByUser($client['id']);
        $hwid      = trim($_SERVER['HTTP_X_HWID'] ?? '');
        $isBrowser = $this->isBrowserRequest();

        if ($hwid === '') {
            if ($isBrowser) {
                return true;
            }

            $message = 'HWID device limit exceeded';
            header('announce: base64:' . base64_encode($message));
            header('X-HWID-Status: ' . $message);
            header('HTTP/1.1 429 Too Many Requests', true, 429);

            return false;
        }

        $isNew = !isset($devices[$hwid]);

        if ($isNew && count($devices) >= $limit) {
            $message = 'HWID device limit exceeded';
            header('announce: base64:' . base64_encode($message));
            header('X-HWID-Status: ' . $message);
            header('HTTP/1.1 429 Too Many Requests', true, 429);
            return false;
        }

        $this->setHwidDevice($client['id'], $hwid, [
            'time'         => time(),
            'user_agent'   => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'device_os'    => $_SERVER['HTTP_X_DEVICE_OS'] ?? '',
            'os_version'   => $_SERVER['HTTP_X_VER_OS'] ?? '',
            'device_model' => $_SERVER['HTTP_X_DEVICE_MODEL'] ?? '',
        ]);

        return true;
    }

    protected function isBrowserRequest()
    {
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $accept    = $_SERVER['HTTP_ACCEPT'] ?? '';

        if ($userAgent === '' && $accept === '') {
            return false;
        }

        $browserPatterns = [
            'Mozilla/',
            'Chrome/',
            'Safari/',
            'Firefox/',
            'Edge/',
            'Edg/',
            'MSIE ',
            'Trident/',
            'Opera/',
            'OPR/',
        ];

        foreach ($browserPatterns as $pattern) {
            if (stripos($userAgent, $pattern) !== false) {
                return true;
            }
        }

        if (stripos($accept, 'text/html') !== false) {
            return true;
        }

        return false;
    }

    public function switchSilence()
    {
        $c = $this->getPacConf();
        $c['silence'] = (($c['silence'] ?: 0) + 1) % 3;
        $this->setPacConf($c);
        $this->ipMenu();
    }

    public function ipMenu()
    {
        $text   = 'Settings -> IP & Logs';
        $pac    = $this->getPacConf();
        $d      = count($pac['deny'] ?: []);
        $w      = count($pac['white'] ?: []);
        $data[] = [
            [
                'text'          => $this->i18n('autoscan') . ': ' . ($pac['autoscan'] ? $this->getTime(strtotime(($pac['autoscan_timeout'] ?: 3600) . ' seconds')) : $this->i18n('off')),
                'callback_data' => '/autoScanTimeout',
            ],
        ];
        if (!empty($pac['autoscan'])) {
            $data[] = [
                [
                    'text'          => $this->i18n('autoblock') . ': ' . $this->i18n($pac['autodeny'] ? 'on' : 'off'),
                    'callback_data' => '/switchBanIp',
                ],
                [
                    'text'          => $this->i18n('notify') . ': ' . ((function ($pac) {
                        switch ($pac['silence']) {
                            case 0:
                                return '🔊';
                            case 1:
                                return '🔈';
                            case 2:
                                return '🔇';
                        }
                    })($pac)),
                    'callback_data' => '/switchSilence',
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('ignorelist') . " ($w)",
                'callback_data' => '/denyList 0 1',
            ],
            [
                'text'          => $this->i18n('blocklist') . " ($d)",
                'callback_data' => '/denyList 0 0',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('analyze'),
                'callback_data' => '/analysisIp',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $text,
            $data ?: false,
        );
    }

    public function ipInRange($ip, $range) {
        [$range, $netmask] = explode('/', $range, 2);
        $rangeDecimal      = ip2long($range);
        $ipDecimal         = ip2long($ip);
        $wildcardDecimal   = pow(2, 32 - $netmask) - 1;
        $netmaskDecimal    = ~$wildcardDecimal;
        return ($ipDecimal & $netmaskDecimal) == ($rangeDecimal & $netmaskDecimal);
    }

    // подозрительные строки логов контейнера: $regexp — «нормальная» строка (см. $this->reg),
    // $reverse = true — ищем НЕ совпадающие с ней; $ranges — массив сетей (совпавшие исключаем)
    // или одна сеть-строка (ищем только по ней). Файлов в /logs больше нет — строки берём из
    // лога контейнера (docker api, stdout/stderr).
    public function suspicious($regexp, string $service, $ranges, $title, $reverse = false)
    {
        foreach ($this->containerLogLines($service) as $l) {
            if (preg_match('~(\d+\.\d+\.\d+\.\d+)~', $l, $m)) {
                if ($reverse xor preg_match($regexp, $l)) {
                    if (is_array($ranges)) {
                        $flag = true;
                        foreach ($ranges as $range) {
                            if ($this->ipInRange($m[1], $range)) {
                                $flag = false;
                                break;
                            }
                        }
                        if ($flag) {
                            $ret[$m[1]][] = [
                                'title' => $title,
                                'log'   => $l,
                            ];
                        }
                    } else {
                        if ($this->ipInRange($m[1], $ranges)) {
                            $ret[$m[1]][] = [
                                'title' => $title,
                                'log'   => $l,
                            ];
                        }
                    }
                }
            }
        }
        return $ret ?: [];
    }

    public function analysisIp(int $page = 0, $return = false)
    {
        $pac = $this->getPacConf();
        $xr  = [];
        foreach (array_merge($pac['white'] ?: [], $pac['deny'] ?: [], ['10.10.0.0/23']) as $v) {
            if (preg_match('~^(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})(?:(/\d{1,2}))?$~', $v, $m)) {
                if (!in_array($m[1] . ($m[2] ?: '/32'), $xr)) {
                    $xr[] = $m[1] . ($m[2] ?: '/32');
                }
            }
        }
        // «свои» IP: кто ходил в /tlgrm... (доступ к боту) и /dns-query (DoH), плюс кто
        // принят ядром xray. Access-логи nginx лежат в общем логе контейнера nginx, поэтому
        // отбираем строки по пути: иначе в исключения попали бы все IP из логов
        foreach ($this->containerLogLines('ng') as $l) {
            if (!preg_match('~(/tlgrm|/dns-query)~', $l)) {
                continue;
            }
            if (preg_match('~(\d+\.\d+\.\d+\.\d+)~', $l, $m)) {
                if (!in_array("{$m[1]}/32", $xr)) {
                    $xr[] = "{$m[1]}/32";
                }
            }
        }
        foreach ($this->containerLogLines('xr') as $l) {
            if (preg_match('~(\d+\.\d+\.\d+\.\d+)(?=.+accepted)~', $l, $m)) {
                if (!in_array("{$m[1]}/32", $xr)) {
                    $xr[] = "{$m[1]}/32";
                }
            }
        }

        // сканеры: строки логов nginx, не похожие на обычный визит на сайт (GET /, favicon, хеш)
        $ip = $this->suspicious($this->reg, 'ng', $xr, 'possibly a scanner', true);

        $r = $this->suspicious('~\d+\.\d+\.\d+\.\d+.+200\s\d+\s0$~', 'up', $xr, 'possibly a Reality Degenerate');
        if (!empty($r)) {
            foreach ($r as $k => $v) {
                if (count($v) > 30) {
                    $ip[$k] = $v;
                }
            }
        }

        if (!empty($return)) {
            return $ip;
        }
        if (!empty($ip)) {
            foreach ($ip as $k => $v) {
                $data[] = [
                    [
                        'text'          => $k,
                        'callback_data' => "/searchLogs $k analysisIp $page 0",
                    ]
                ];
            }
            $all  = (int) ceil(count($data) / $this->limit);
            $page = min($page, $all - 1);
            $page = $page < 0 ? $all - 1 : $page;
            $data = array_slice($data ?: [], $page * $this->limit, $this->limit);
            if ($all > 1) {
                $data[] = [
                    [
                        'text'          => '<<',
                        'callback_data' => "/analysisIp " . ($page - 1 >= 0 ? $page - 1 : $all - 1),
                    ],
                    [
                        'text'          => ($page + 1) . '/' . $all,
                        'callback_data' => "/analysisIp $page",
                    ],
                    [
                        'text'          => '>>',
                        'callback_data' => "/analysisIp " . ($page < $all - 1 ? $page + 1 : 0),
                    ],
                ];
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/ipMenu",
            ],
        ];
        $this->update($this->input['from'], $this->input['message_id'], count($ip) ?: 'empty', $data);
    }

    public function searchLogs($search, $fun = false, $page = 0, $white = 0)
    {
        if (preg_match('~^\d+\.\d+\.\d+\.\d+$~', $search)) {
            $info = file_get_contents("https://ipinfo.io/$search/json", context: stream_context_create(['http' => ['timeout' => 2]]));
            $text = "$search\n<pre>$info</pre>";
            $data[] = [
                [
                    'text'          => $this->i18n('block'),
                    'callback_data' => "/denyIp $search" . ($fun ? " $fun $page $white" : ''),
                ],
                [
                    'text'          => $this->i18n('ignore'),
                    'callback_data' => "/whiteIp $search" . ($fun ? " $fun $page $white" : ''),
                ],
            ];
            $data[] = [
                [
                    'text'          => $this->i18n('all logs'),
                    'callback_data' => "/searchIp $search",
                ],
                [
                    'text'          => $this->i18n('suspicious log'),
                    'callback_data' => "/searchSuspiciousIp $search",
                ],
            ];
            if (!empty($fun)) {
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/$fun $page" . ($white ? " $white" : ''),
                    ],
                ];
                $this->update($this->input['from'], $this->input['message_id'], $text, button: $data);
            } else {
                if (empty($this->input['callback_id'])) {
                    $this->delete($this->input['from'], $this->input['message_id']);
                }
                $this->send($this->input['from'], $text, button: $data);
            }
        }
    }

    public function searchIp($ip)
    {
        // файлов логов больше нет: ищем IP в логах контейнеров (хвост из docker api)
        foreach ($this->logServices as $v) {
            foreach ($this->containerLogLines($v, 5000) as $l) {
                if (preg_match('~' . preg_quote($ip) . '~', $l)) {
                    $res[$v][] = $l . "\n";
                }
            }
        }
        if (!empty($res)) {
            foreach ($res as $k => $v) {
                $head= "$k:\n";
                $t = array_chunk($v, 10);
                foreach ($t as $j) {
                    $text = "$head<pre>";
                    foreach ($j as $i) {
                        $text .= htmlspecialchars($i, ENT_HTML5, 'UTF-8');
                    }
                    $text .= '</pre>';
                    $this->send($this->input['from'], $text, $this->input['message_id']);
                }
            }
        } else {
            $this->answer($this->input['callback_id'], 'empty');
        }
    }

    public function searchSuspiciousIp($ip)
    {
        $t = [
            $this->suspicious('~\d+\.\d+\.\d+\.\d+.+200\s\d+\s0$~', 'up', "$ip/32", 'possibly a Reality Degenerate'),
            $this->suspicious($this->reg, 'ng', "$ip/32", 'possibly a scanner', true),
        ];
        foreach ($t as $r) {
            if (!empty($r)) {
                foreach ($r as $v) {
                    foreach ($v as $k) {
                        $logs[$k['title']][] = $k['log'];
                    }
                }
            }
        }
        if (!empty($logs)) {
            foreach ($logs as $k => $v) {
                $head= "$k:\n";
                $t = array_chunk($v, 10);
                foreach ($t as $j) {
                    $text = "$head<pre>";
                    foreach ($j as $i) {
                        $text .= htmlspecialchars($i, ENT_HTML5, 'UTF-8');
                    }
                    $text .= '</pre>';
                    $this->send($this->input['from'], $text, $this->input['message_id']);
                }
            }
        } else {
            $this->answer($this->input['callback_id'], 'empty');
        }
    }

    public function importIps($type)
    {
        switch ($type) {
            case 'telegram':
                $r = file_get_contents('https://core.telegram.org/resources/cidr.txt');
                if (!empty($r)) {
                    $domains = explode("\n", $r);
                }
                break;
            case 'gcore':
                $r = json_decode(file_get_contents('https://api.gcore.com/cdn/public-ip-list'), true);
                if (!empty($r['addresses'])) {
                    $domains = $r['addresses'];
                }
                break;
            case 'cloudflare':
                $r = json_decode(file_get_contents('https://api.cloudflare.com/client/v4/ips'), true);
                if (!empty($r['result']['ipv4_cidrs'])) {
                    $domains = $r['result']['ipv4_cidrs'];
                }
                break;
        }
        if (!empty($domains = array_filter($domains ?: [], fn($e) => preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}/\d{1,2}~', $e)))) {
            $this->addInclude(implode(',', $domains), 'white');
        }
    }

    public function denyList($page = 0, $white = 0)
    {
        $text    = 'Menu -> IP -> ' . ($white ? 'ignore' : 'block') . 'list';
        $list    = $white ? 'white' : 'deny';
        // поиск по вхождению фразы (ключи здесь числовые, поэтому ищем только по значениям)
        $filter  = $this->listFilter($list);
        $domains = $this->listFilterApply((array) ($this->getPacConf()[$list] ?: []), $filter, false, true);
        $all     = (int) ceil(count($domains) / $this->limit);
        $page    = min($page, $all - 1);
        $page    = $page < 0 ? $all - 1 : $page;

        $data[] = $this->listSearchRow($list, count($domains));

        if (!empty($white)) {
            $data[] = [
                [
                    'text'          => $this->i18n('telegram IPs'),
                    'callback_data' => "/importIps telegram",
                ],
            ];
            $data[] = [
                [
                    'text'          => $this->i18n('gcore IPs'),
                    'callback_data' => "/importIps gcore",
                ],
            ];
            $data[] = [
                [
                    'text'          => $this->i18n('cloudflare IPs'),
                    'callback_data' => "/importIps cloudflare",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => "/include " . ($white ? 'white' : 'deny'),
            ],
        ];
        if (!empty($domains)) {
            foreach (array_slice($domains, $page * $this->limit, $this->limit) as $v) {
                $data[] = [
                    [
                        'text'          => $v,
                        'callback_data' => "/searchLogs $v denyList $page $white",
                    ],
                    [
                        'text'          => $this->i18n('delete'),
                        'callback_data' => "/allowIp $v $page" . ($white ? " 1" : ''),
                    ],
                ];
            }
            if ($all > 1) {
                $data[] = [
                    [
                        'text'          => '<<',
                        'callback_data' => "/denyList " . ($page - 1 >= 0 ? $page - 1 : $all - 1) . ($white ? " 1" : ' 0'),
                    ],
                    [
                        'text'          => ($page + 1) . '/' . $all,
                        'callback_data' => "/denyList $page" . ($white ? " 1" : ' 0'),
                    ],
                    [
                        'text'          => '>>',
                        'callback_data' => "/denyList " . ($page < $all - 1 ? $page + 1 : 0) . ($white ? " 1" : ' 0'),
                    ],
                ];
            }
            $data[] = [
                [
                    'text'          => $this->i18n('delete all'),
                    'callback_data' => "/cleanDeny" . ($white ? " 1" : ''),
                ],
            ];
        }

        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/ipMenu",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $text,
            $data ?: false,
        );
    }

    public function cleanDeny($white = 0)
    {
        $pac = $this->getPacConf();
        unset($pac[$white ? 'white' : 'deny']);
        $this->setPacConf($pac);
        $this->syncDeny();
        $this->ipMenu();
    }

    public function denyIp($ip, $fun = false, $page = 0, $white = 0)
    {
        $pac = $this->getPacConf();
        if (is_array($ip)) {
            foreach ($ip as $v) {
                $pac['deny'][] = $v;
                if (($t = array_search($v, $pac['white'] ?: [])) !== false) {
                    unset($pac['white'][$t]);
                }
            }
        } else {
            $pac['deny'][] = $ip;
            if (($t = array_search($ip, $pac['white'] ?: [])) !== false) {
                unset($pac['white'][$t]);
            }
        }
        $this->setPacConf($pac);
        if (empty($fun)) {
            $this->delete($this->input['from'], $this->input['message_id']);
        }
        $this->syncDeny();
        if (!empty($fun)) {
            $this->{$fun}($page, $white);
        }
    }

    public function whiteIp($ip, $fun = false, $page = 0, $white = 0)
    {
        $pac = $this->getPacConf();
        if (is_array($ip)) {
            foreach ($ip as $v) {
                $pac['white'][] = $v;
                if (($t = array_search($v, $pac['deny'] ?: [])) !== false) {
                    unset($pac['deny'][$t]);
                }
            }
        } else {
            $pac['white'][] = $ip;
            if (($t = array_search($ip, $pac['deny'] ?: [])) !== false) {
                unset($pac['deny'][$t]);
            }
        }
        $this->setPacConf($pac);
        if (empty($fun)) {
            $this->delete($this->input['from'], $this->input['message_id']);
        }
        $this->syncDeny();
        if (!empty($fun)) {
            $this->{$fun}($page, $white);
        }
    }

    public function allowIp($ip, $page, $white = 0)
    {
        $pac = $this->getPacConf();
        unset($pac[$white ? 'white' : 'deny'][array_search($ip, $pac[$white ? 'white' : 'deny'])]);
        $this->setPacConf($pac);
        $this->syncDeny();
        $this->denyList($page, $white);
    }

    public function syncDeny()
    {
        $pac = $this->getPacConf();
        // IP, ходившие в /tlgrm...: access-логи nginx теперь в общем stdout контейнера,
        // поэтому берём только строки с /tlgrm — иначе в allow попали бы все IP из логов
        if (preg_match_all('~^(\d+\.\d+\.\d+\.\d+)[^\n]*/tlgrm~m', $this->containerLogs('ng'), $m)) {
            foreach ($m[1] as $v) {
                $xr[$v] = true;
            }
        }
        $text = '';
        if (!empty($xr)) {
            foreach (array_keys($xr) as $v) {
                $text .= "allow $v;\n";
            }
        }
        if (!empty($pac['white'])) {
            $pac['white'] = array_unique($pac['white']);
            sort($pac['white']);
            foreach ($pac['white'] as $v) {
                $text .= "allow $v;\n";
            }
        }
        if (!empty($pac['deny'])) {
            $pac['deny'] = array_unique($pac['deny']);
            sort($pac['deny']);
            foreach ($pac['deny'] as $k => $v) {
                if (!in_array($v, $pac['white'] ?: []) && !in_array($v, array_keys($xr ?: []))) {
                    $text .= "deny $v;\n";
                } else {
                    unset($pac['deny'][$k]);
                }
            }
        }
        $this->setPacConf($pac);
        file_put_contents('/config/deny', $text ?: '');
        $this->dockerExec('nginx -s reload', 'up');
    }

    public function linkXray($i, $s = false)
    {
        $c      = $this->getXray();
        $pac    = $this->getPacConf();
        $domain = $this->getDomain($pac['transport'] != 'Reality');
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash   = $this->getHashBot();
        // ссылка не привязана к ядру: отпечаток берём из настройки v2ray; пусто —
        // параметр fp не ставим, клиент применит свой дефолт/значение из конфига
        $fp      = $this->fingerprint('v2ray', $pac);
        $fpParam = $fp !== '' ? "&fp=$fp" : '';
        $si     = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 'si',
            's' => $c['inbounds'][0]['settings']['clients'][$i]['id'],
        ]));
        $v2     = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 's',
            's' => $c['inbounds'][0]['settings']['clients'][$i]['id'],
        ]));

        switch ($s) {
            case 1:
                return "v2rayng://install-config?url=$v2#{$c['inbounds'][0]['settings']['clients'][$i]['id']}";
            case 2:
                return "sing-box://import-remote-profile/?url={$si}#{$c['inbounds'][0]['settings']['clients'][$i]['email']}";

            default:
                switch ($pac['transport']) {
                    case 'Reality':
                        $link = "vless://{$c['inbounds'][0]['settings']['clients'][$i]['id']}@$domain:443"
                                    . "?security=reality"
                                    . "&sni={$c['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0]}"
                                    . $fpParam . "&pbk={$pac['xray']}"
                                    . "&sid={$c['inbounds'][0]['streamSettings']['realitySettings']['shortIds'][0]}"
                                    . "&support-x25519mlkem768=true"
                                    . "&type=tcp"
                                    . "&flow=xtls-rprx-vision"
                                    . "#{$c['inbounds'][0]['settings']['clients'][$i]['email']}";
                        break;
                    case 'xhttp':
                        $link = "vless://{$c['inbounds'][0]['settings']['clients'][$i]['id']}@$domain:443"
                                    . "?security=tls"
                                    . "&type=xhttp"
                                    . "&headerType="
                                    . "&path=%2Fws$hash"
                                    . "&host=$domain"
                                    . "&flow="
                                    . "&mode=packet-up"
                                    . "&extra=%7B%22xmux%22%3A%7B%22cMaxReuseTimes%22%3A0%2C%22maxConcurrency%22%3A%2216-32%22%2C%22maxConnections%22%3A0%2C%22hKeepAlivePeriod%22%3A0%2C%22hMaxRequestTimes%22%3A%22600-900%22%2C%22hMaxReusableSecs%22%3A%221800-3000%22%7D%2C%22headers%22%3A%7B%7D%2C%22noGRPCHeader%22%3Afalse%2C%22xPaddingBytes%22%3A%22100-1000%22%2C%22scMaxEachPostBytes%22%3A1000000%2C%22scMinPostsIntervalMs%22%3A30%2C%22scStreamUpServerSecs%22%3A%2220-80%22%7D"
                                    . "&sni=$domain"
                                    . $fpParam
                                    . "&alpn=h2"
                                    . "#{$c['inbounds'][0]['settings']['clients'][$i]['email']}";
                        break;

                    default:
                        $link =  "vless://{$c['inbounds'][0]['settings']['clients'][$i]['id']}@$domain:443"
                                    . "?flow="
                                    . "&path=%2Fws$hash"
                                    . "&security=tls"
                                    . "&sni=$domain"
                                    . $fpParam
                                    . "&type=ws"
                                    . "#{$c['inbounds'][0]['settings']['clients'][$i]['email']}";
                        break;
                }
                return $link;

        }
    }

    public function dockerApi($url, $method = 'GET', $data = [])
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST    => $method,
            CURLOPT_POSTFIELDS       => !empty($data) ? json_encode($data) : null,
            CURLOPT_URL              => "http://localhost$url",
            CURLOPT_RETURNTRANSFER   => true,
            CURLOPT_UNIX_SOCKET_PATH => '/var/run/docker.sock',
            CURLOPT_CONNECTTIMEOUT   => 10,
            CURLOPT_TIMEOUT          => 600,
        ]);
        $r = json_decode(curl_exec($ch), true);
        return $r;
    }

    public function cleanDocker()
    {
        $r = $this->dockerApi('/images/json');
        foreach ($r as $v) {
            if (!empty($v['RepoTags'])) {
                foreach ($v['RepoTags'] as $j) {
                    if (preg_match('~^mercurykd/vpnbot~', $j)) {
                        $i[] = $v['Id'];
                        break;
                    }
                }
            }
        }
        $r = $this->dockerApi('/containers/json?all=1');
        foreach ($r as $v) {
            if (preg_match('~^mercurykd/vpnbot~', $v['Image'])) {
                $c[] = $v['ImageID'];
            }
        }
        if (!empty($d = array_diff($i, $c))) {
            foreach ($d as $v) {
                $this->dockerApi("/images/$v", 'DELETE');
            }
        }
        $this->dockerApi('/images/prune', 'POST', ['dangling' => true]);
        $this->dockerApi('/build/prune', 'POST');
    }

    public function naiveMenu()
    {
        $pac    = $this->getPacConf();
        $domain = $this->getDomain();
        $text[] = "Menu -> NaiveProxy";
        $np     = $this->getHashSubdomain('np');
        $text[] = "<code>https://{$pac['naive']['user']}:{$pac['naive']['pass']}@$np.$domain</code>";
        $data[] = [
            [
                'text'          => $this->i18n('change subdomain'),
                'callback_data' => "/changeNaiveSubdomain",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('change login'),
                'callback_data' => "/changeNaiveUser",
            ],
            [
                'text'          => $this->i18n('change password'),
                'callback_data' => "/changeNaivePass",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        return [
            'text' => implode("\n", $text),
            'data' => $data,
        ];
    }

    public function hysteriaMenu()
    {
        $pac    = $this->getPacConf();
        $f      = '/docker/compose';
        $c      = yaml_parse_file($f)['services'];
        $port   = explode(':', $c['hy']['ports'][0])[0];
        $domain = $this->getDomain();
        $pass = $pac['hysteria_pass'] ?? '';
        $text[] = "Menu -> Hysteria";
        $text[] = "server: " . ($port? "<code>$domain:$port</code>" : 'port unavailable');
        $text[] = "passwd: <code>$pass</code>";
        $data[] = [
            [
                'text'          => $this->i18n('change password'),
                'callback_data' => "/changeHysteriaPass",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        return [
            'text' => implode("\n", $text),
            'data' => $data,
        ];
    }

    public function mirrorMenu()
    {
        $ip     = $this->getPacConf()['domain'] ?: $this->ip;
        $text[] = "Menu -> Mirror";
        $text[] = <<<PNG
                    <pre>client -> intermediate VPS -> vpnbot
                                         ^           |
                                         |  install  |
                                         |  mirror   |
                                          -----------
                    </pre>
                    PNG;
        $data[] = [
            [
                'text'          => $this->i18n('download'),
                'callback_data' => "/getMirror",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        return [
            'text' => implode("\n", $text),
            'data' => $data,
        ];
    }

    public function getMirror()
    {
        $s = file_get_contents('/mirror/start_socat.sh');
        $p = $this->getPorts();
        $t = str_replace([
            '~ip~',
            '~tg~',
            '~ss~',
            '~wg1~',
            '~wg2~',
        ], [
            getenv('IP'),
            $p['tg']['port'],
            $p['ss']['port'],
            $p['wg']['port'],
            $p['wg1']['port'],
        ], $s);
        $this->sendFile($this->input['from'], new CURLStringFile($t, 'socat.sh', 'application/x-sh'));
    }

    public function ocMenu()
    {
        $pac    = $this->getPacConf();
        $domain = $this->getDomain();
        $ocserv = file_get_contents('/config/ocserv.conf');
        preg_match('~^camouflage_secret[^\n]+?"([^"]+)*"~sm', $ocserv, $m);
        $cs = $m[1] ?? '';
        preg_match('~^dns = ([^\n]+)~sm', $ocserv, $m);
        $dns = $m[1] ?? '';
        preg_match('~^expose-iroutes = (true)~sm', $ocserv, $m);
        $expose = $m[1] ?? '';
        $pass   = htmlspecialchars($pac['ocserv']);
        $text[] = "Menu -> OpenConnect";
        if (!empty($cs)) {
            $oc = $this->getHashSubdomain('oc');
            $text[] = "<code>https://$oc.$domain/?$cs</code>";
        }
        $text[] = "password: <span class='tg-spoiler'>$pass</span>";
        $data[] = [
            [
                'text'          => $this->i18n('change subdomain'),
                'callback_data' => "/changeOcDomain",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('change secret'),
                'callback_data' => "/changeCamouflage",
            ],
            [
                'text'          => $this->i18n('change password'),
                'callback_data' => "/changeOcPass",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('dns') . ": $dns",
                'callback_data' => "/changeOcDns",
            ],
        ];
        $data[] = [
            [
                'text'          =>  $this->i18n('listSubnet') . ' (' . count((array) ($pac['subnets'] ?? [])) . ')',
                'callback_data' => "/subnet 0_0_1",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('expose-iroutes') . ' ' . $this->i18n($expose ? 'on' : 'off'),
                'callback_data' => "/changeOcExpose",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('add peer'),
                'callback_data' => "/addOcUser",
            ],
        ];
        $clients = $this->getClientsOc();
        foreach ($clients as $k => $v) {
            $data[] = [
                [
                    'text'          => $this->i18n('delete') . " $v",
                    'callback_data' => "/deloc $k",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        return [
            'text' => implode("\n", $text),
            'data' => $data,
        ];
    }

    public function changeOcExpose()
    {
        $c = file_get_contents('/config/ocserv.conf');
        preg_match('~^expose-iroutes = ([^\n]+)~sm', $c, $m);
        $t = preg_replace('~^expose-iroutes[^\n]+~sm', "expose-iroutes = " . (($m[1] ?? '') == 'true' ? 'false' : 'true'), $c);
        $this->restartOcserv($t);
        $this->menu('oc');
    }

    public function deloc($i)
    {
        $clients = $this->getClientsOc();
        foreach ($clients as $k => $v) {
            if ($i == $k) {
                $this->dockerExec("ocpasswd -c /etc/ocserv/ocserv.passwd -d $v", 'oc');
                break;
            }
        }
        $this->menu('oc');
    }

    public function delxr($i)
    {
        $r  = $this->getXray();
        $st = $this->getXrayStats();
        foreach ($r['inbounds'][0]['settings']['clients'] as $k => $v) {
            if ($i == $k) {
                $this->deleteHwidUser($r['inbounds'][0]['settings']['clients'][$k]['id']);
                unset($r['inbounds'][0]['settings']['clients'][$k]);
                unset($st['users'][$k]);
                $this->setXrayStats($st);
                $this->restartXray($r);
                $this->adguardXrayClients();
                break;
            }
        }
        $this->xray();
    }

    public function getClientsOc()
    {
        $users = array_filter(explode("\n", file_get_contents('/config/ocserv.passwd')), fn ($e) => !empty($e));
        return array_map(fn($e) => explode(':', $e)[0], $users);
    }

    public function addocus($user)
    {
        $pac = $this->getPacConf();
        $this->dockerExec("echo '{$pac['ocserv']}' | ocpasswd -c /etc/ocserv/ocserv.passwd $user", 'oc');
        $this->menu('oc');
    }

    public function addxrus($users)
    {
        $c     = $this->getXray();
        $p     = $this->getPacConf();
        $users = array_map(fn ($e) => trim($e), explode(',', $users));
        $users = array_map(fn ($e) => explode(':', $e), $users);
        foreach ($c['inbounds'][0]['settings']['clients'] as $k => $v) {
            $uuids[]  = $v['id'];
            $emails[] = $v['email'];
        }
        foreach ($users as $user) {
            $uuid = $user[1] ?: trim($this->dockerExecOut('xray uuid', 'xr'));
            if (in_array($uuid, $uuids ?: []) || in_array($user[0], $emails ?: [])) {
                $this->send($this->input['chat'], "user {$user[0]} already exists");
                return $this->xray();
            }
            $c['inbounds'][0]['settings']['clients'][] = $p['transport'] != 'Reality' ? [
                    'id'    => $uuid,
                    'email' => $user[0],
                ] : [
                    'id'    => $uuid,
                    'flow'  => 'xtls-rprx-vision',
                    'email' => $user[0],
            ];
        }
        $this->restartXray($c);
        $this->adguardXrayClients();
        if (count($users) == 1) {
            $this->userXr(count($c['inbounds'][0]['settings']['clients']) - 1);
        } else {
            $this->xray();
        }
    }

    public function setTimerXr($time, $i)
    {
        $c = $this->getXray();
        if (empty($time)) {
            unset($c['inbounds'][0]['settings']['clients'][$i]['time']);
        } else {
            $time = strtotime($time);
            if ($time === false) {
                $this->send($this->input['chat'], 'wrong format');
                return;
            }
            $c['inbounds'][0]['settings']['clients'][$i]['time'] = $time;
        }
        $this->restartXray($c, 1);
        if (!empty($c['inbounds'][0]['settings']['clients'][$i]['off'])) {
            $this->switchXr($i, 0, 1);
        } else {
            $this->userXr($i);
        }
    }

    public function switchXr($i, $nm = 0, $time = false)
    {
        $c = $this->getXray();
        if (empty($time)) {
            unset($c['inbounds'][0]['settings']['clients'][$i]['time']);
        }
        if (empty($c['inbounds'][0]['settings']['clients'][$i]['off'])) {
            $c['inbounds'][0]['settings']['clients'][$i]['off'] = $c['inbounds'][0]['settings']['clients'][$i]['id'];
            $c['inbounds'][0]['settings']['clients'][$i]['id']  = trim($this->dockerExecOut('xray uuid', 'xr'));
        } else {
            $c['inbounds'][0]['settings']['clients'][$i]['id'] = $c['inbounds'][0]['settings']['clients'][$i]['off'];
            unset($c['inbounds'][0]['settings']['clients'][$i]['off']);
        }
        $this->restartXray($c);
        if (empty($nm)) {
            $this->userXr($i);
        }
    }

    public function renXrUs($name, $i)
    {
        $c = $this->getXray();
        $c['inbounds'][0]['settings']['clients'][$i]['email'] = $name;
        $this->restartXray($c);
        $this->adguardXrayClients();
        $this->userXr($i);
    }

    // транзакция над файлом статистики: чтение-изменение-запись под одной блокировкой,
    // иначе крон успевает записать старые цифры поверх сброса из меню
    public function updateXrayStats(callable $fn)
    {
        $f = @fopen('/config/xray.stats', 'c+');
        if (!$f) {
            return false;
        }
        $locked = flock($f, LOCK_EX);
        $p      = json_decode((string) stream_get_contents($f), true);
        $p      = $fn(is_array($p) ? $p : []);
        $json   = json_encode($p);
        ftruncate($f, 0);
        rewind($f);
        $len = fwrite($f, $json);
        fflush($f);
        if ($locked) {
            flock($f, LOCK_UN);
        }
        fclose($f);
        return $len === strlen($json);
    }

    // чтение под разделяемой блокировкой: крон и бот пишут один и тот же файл
    public function getXrayStats()
    {
        $f = @fopen('/config/xray.stats', 'r');
        if (!$f) {
            return [];
        }
        $locked  = flock($f, LOCK_SH);
        $decoded = json_decode((string) stream_get_contents($f), true);
        if ($locked) {
            flock($f, LOCK_UN);
        }
        fclose($f);
        return is_array($decoded) ? $decoded : [];
    }

    public function setXrayStats($x)
    {
        $json = json_encode($x);
        if ($json === false) {
            return false;
        }
        $f = @fopen('/config/xray.stats', 'c+');
        if (!$f) {
            return false;
        }
        $locked = flock($f, LOCK_EX);
        ftruncate($f, 0);
        rewind($f);
        $len = fwrite($f, $json);
        fflush($f);
        if ($locked) {
            flock($f, LOCK_UN);
        }
        fclose($f);
        return $len === strlen($json);
    }

    // значение одного счётчика ядра (null — счётчика нет / ядро не ответило)
    public function xrayStatValue(string $name): ?int
    {
        $r = json_decode($this->dockerExecOut('xray api stats --server=127.0.0.1:8080 -name ' . escapeshellarg($name) . ' 2>&1', 'xr'), true);
        return isset($r['stat']['value']) ? (int) $r['stat']['value'] : null;
    }

    // обнуляет счётчики в самом ядре (без перезапуска, клиентов не рвёт).
    // $pattern: '' — всё, 'user>>>email>>>' — один пользователь
    public function resetXrayStatCounters(string $pattern = '', string $verify = 'inbound>>>vless_tls>>>traffic>>>downlink'): bool
    {
        $before = $this->xrayStatValue($verify);
        $out    = trim($this->dockerExecOut(
            'xray api statsquery --server=127.0.0.1:8080 -pattern ' . escapeshellarg($pattern) . ' -reset 2>&1',
            'xr'
        ));
        // statsquery всегда печатает json (хотя бы {}); пусто/ошибка = ядро не ответило
        if ($out === '' || preg_match('~failed|error|refused|unknown flag|flag provided but not defined|not found~i', $out)) {
            return false;
        }
        // проверяем, что счётчик реально обнулился (а не «команда прошла, но ничего не сделала»)
        $after = $this->xrayStatValue($verify);
        return $after === null || ($before !== null && $after < $before);
    }

    public function resetXrUser($i)
    {
        $xr   = $this->getXray();
        $mail = (string) ($xr['inbounds'][0]['settings']['clients'][$i]['email'] ?? '');
        // сначала убираем из файла, чтобы collectSession при возможном рестарте не вернул старые цифры
        $c = $this->getXrayStats();
        unset($c['users'][$i]);
        $this->setXrayStats($c);
        // штатно — гасим счётчики пользователя в ядре, рестарт (обрыв всех клиентов) только как фолбэк
        if ($mail === '' || !$this->resetXrayStatCounters("user>>>{$mail}>>>", "user>>>{$mail}>>>traffic>>>downlink")) {
            $this->restartXray($xr);
        }
        $this->userXr($i);
    }

    public function resetXrStats($nomenu = false)
    {
        // сбрасываем счётчики в ядре через API: перезапуск ядра рвал все соединения,
        // а если ядро не поднималось — файл оставался пустым, а цифры возвращались из API
        $reset = $this->resetXrayStatCounters();
        if (!$reset) {
            $this->restartXray($this->getXray());
        }
        // файл чистим после рестарта: collectSession() внутри успел бы записать старое
        $this->setXrayStats([]);
        if (empty($nomenu)) {
            $this->xray();
        }
    }

    public function listXr($i)
    {
        $c = $this->getPacConf();
        $c['xtlslist'] = $i;
        $this->setPacConf($c);
        $this->xray();
    }

    public function templateAdd($type)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send the template file:",
            $this->input['message_id'],
            reply: 'send the template file:',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'addTemplate',
            'args'           => [$type],
        ];
    }

    public function autoScanTimeout()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send time like 1 hour or 1 day etc",
            $this->input['message_id'],
            reply: 'send time like 1 hour or 1 day etc',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setAutoScanTimeout',
            'args'           => [],
        ];
    }

    public function setAutoScanTimeout($time)
    {
        $pac = $this->getPacConf();
        if (empty($time)) {
            unset($pac['autoscan_timeout']);
            unset($pac['autoscan']);
        } elseif ($t = strtotime($time, 0)) {
            $pac['autoscan_timeout'] = $t;
            $pac['autoscan'] = 1;
        } else {
            $this->send($this->input['from'], "$time - wrong format", $this->input['message_id']);
        }
        $this->setPacConf($pac);
        $this->ipMenu();
    }

    public function templateCopy($type)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send the template name",
            $this->input['message_id'],
            reply: 'send the template name',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'copyTemplate',
            'args'           => [$type],
        ];
    }

    public function addTemplate($n, $type)
    {
        if (empty($this->input['caption'])) {
            $this->send($this->input['chat'], 'empty name');
            return;
        }
        $r    = $this->request('getFile', ['file_id' => $this->input['file_id']]);
        $json = json_decode(file_get_contents($this->file . $r['result']['file_path']), true);
        if ($json === false) {
            $this->send($this->input['chat'], 'wrong format');
            return;
        }
        $pac = $this->getPacConf();
        $pac["{$type}templates"][$this->input['caption']] = $json;
        $this->setPacConf($pac);
        $this->templates($type);
    }

    public function saveTemplate($name, $type, $json)
    {
        if (json_decode($json, true) === false) {
            return [
                'status'  => false,
                'message' => 'wrong format',
            ];
        }
        $pac = $this->getPacConf();
        switch ($name) {
            case 'origin':
                file_put_contents("/config/$type.json", json_encode(json_decode($json, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                break;

            default:
                $pac["{$type}templates"][$name] = json_decode($json, true);
                break;
        }
        $this->setPacConf($pac);
        return [
            'status' => true,
        ];
    }

    public function delTemplate($type, $name)
    {
        $pac = $this->getPacConf();
        unset($pac["{$type}templates"][base64_decode($name)]);
        $this->setPacConf($pac);
        $this->templates($type);
    }

    public function copyTemplate($name, $type)
    {
        $pac  = $this->getPacConf();
        $pac["{$type}templates"][$name] = json_decode(file_get_contents("/config/$type.json"), true);
        $this->setPacConf($pac);
        $this->templates($type);
    }

    public function downloadOrigin($type)
    {
        $f = new \CURLFile("/config/$type.json", 'application/json', 'origin.json');
        $this->sendFile($this->input['chat'], $f);
    }

    public function downloadTemplate($type, $name)
    {
        $pac = $this->getPacConf();
        $f = new \CURLStringFile(json_encode($pac["{$type}templates"][base64_decode($name)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), base64_decode($name) . '.json', 'application/json');
        $this->sendFile($this->input['chat'], $f);
    }

    public function defaultTemplate($type, $name)
    {
        $pac = $this->getPacConf();
        if (!empty($name)) {
            $pac["default{$type}template"] = $name;
        } else {
            unset($pac["default{$type}template"]);
        }
        $this->setPacConf($pac);
        $this->templates($type);
    }

    public function templates($type)
    {
        $pac    = $this->getPacConf();
        $domain = $this->getDomain();
        $hash   = $this->getHashBot();
        $text[] = "Menu -> " . $this->i18n('xray') . " -> " . $this->i18n($type) . " templates";
        $text[] = <<<TEXT
            <code>~outbound~</code>
            <code>~pac~</code>
            <code>~package~</code>
            <code>~process~</code>
            <code>~subnet~</code>
            <code>~block~</code>
            <code>~warp~</code>
            <code>~dns~</code>
            <code>~dnspath~</code>
            <code>~uid~</code>
            <code>~domain~</code>
            <code>~directdomain~</code>
            <code>~cdndomain~</code>
            <code>~short_id~</code>
            <code>~email~</code>
            <code>~public_key~</code>
            <code>~server_name~</code>
            <code>~ip~</code>
            TEXT;
        $templates = $pac["{$type}templates"];

        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => "/templateAdd $type",
            ],
        ];
        $data[] = [
            [
                'text'          => "origin",
                'web_app' => ['url' => "https://$domain/pac$hash?t=te&ty=$type"],
            ],
            [
                'text'          => $this->i18n('download'),
                'callback_data' => "/downloadOrigin $type",
            ],
            [
                'text'          => $this->i18n('copy'),
                'callback_data' => "/templateCopy $type",
            ],
            [
                'text'          => $this->i18n($pac["default{$type}template"] && !empty($pac["{$type}templates"][base64_decode($pac["default{$type}template"])]) ? 'off' : 'on'),
                'callback_data' => "/defaultTemplate $type",
            ],
        ];
        foreach ($templates as $k => $v) {
            $data[] = [
                [
                    'text'          => $k,
                    'web_app' => ['url' => "https://$domain/pac$hash?t=te&ty=$type&te=" . urlencode($k)],
                ],
                [
                    'text'          => $this->i18n('download'),
                    'callback_data' => "/downloadTemplate $type " . base64_encode($k),
                ],
                [
                    'text'          => $this->i18n('delete'),
                    'callback_data' => "/delTemplate $type " . base64_encode($k),
                ],
                [
                    'text'          => $this->i18n($pac["default{$type}template"] == base64_encode($k) ? 'on' : 'off'),
                    'callback_data' => "/defaultTemplate $type " . base64_encode($k),
                ],
            ];
        }

        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/xray",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function mainOutbound()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send name",
            $this->input['message_id'],
            reply: 'send name',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setMainOutbound',
            'args'           => [],
        ];
    }

    public function setMainOutbound($text)
    {
        $pac = $this->getPacConf();
        if (!empty($text)) {
            $pac['outbound'] = $text;
        } else {
            unset($pac['outbound']);
        }
        $this->setPacConf($pac);
        $this->xray();
    }

    // сокращённое представление ссылки для кнопок: scheme://ключ...@host:port
    public function hopText(string $link): string
    {
        if (preg_match('~^([a-z0-9]+://)([^@]{1,6})[^@]*@([^/?]+)~i', $link, $m)) {
            return $m[1] . rawurldecode($m[2]) . '...@' . $m[3];
        }
        return '...';
    }

    public function addHop()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} " . $this->i18n('enter outbound link'),
            $this->input['message_id'],
            reply: $this->i18n('enter outbound link'),
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setHop',
            'args'           => [],
        ];
    }

    public function setHop($text)
    {
        $pac  = $this->getPacConf();
        $link = trim((string) $text);
        if (empty($link) || preg_match('~^(0|off|-)$~i', $link)) {
            unset($pac['hop']);
            $this->setPacConf($pac);
            $this->xray();
            return;
        }
        if (empty($hop = $this->normalizeOutbound($link))) {
            $this->send(
                $this->input['chat'],
                "@{$this->input['username']} " . $this->i18n('invalid outbound link'),
                $this->input['message_id'],
            );
            $this->xray();
            return;
        }
        // полный конфиг (.conf/json) сохраняем уже как каноническую ссылку
        $pac['hop'] = $hop;
        $this->setPacConf($pac);
        $this->xray();
    }

    public function getBytes($bytes)
    {
        $t     = [
            'B',
            'KB',
            'MB',
            'GB',
            'TB',
            'PB',
        ];
        $bytes = max(0, (float) $bytes);
        $i     = 0;
        while ($bytes >= 1024 && $i < count($t) - 1) {
            $bytes /= 1024;
            $i++;
        }
        // без шкалы выше PB счётчик просто упирается в последнюю единицу,
        // а не возвращает пустую строку (раньше всё >= 1 ТБ показывалось как «↓»)
        return round($bytes, $i > 0 ? 2 : 0) . " {$t[$i]}";
    }

    public function xray($page = 0)
    {
        $c      = $this->getXray();
        $p      = $this->getPacConf();
        $text[] = "Menu -> " . $this->i18n('xray');
        if (!empty($c['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0])) {
            $text[] = "fake domain: <code>{$c['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0]}</code>";
        }
        $text[] = 'transport: ' . (($p['transport'] ?? '') ?: 'Websocket');
        $st = $this->getXrayStats();
        $td = $this->getBytes(($st['global']['download'] ?? 0) + ($st['session']['download'] ?? 0));
        $tu = $this->getBytes(($st['global']['upload'] ?? 0) + ($st['session']['upload'] ?? 0));
        $text[] = "↓$td  ↑$tu";
        // значения целиком в шапку: в кнопку они не помещаются
        if (!empty($p['hop'])) {
            $text[] = $this->i18n('dialer') . ': <code>' . htmlspecialchars($p['hop']) . '</code>';
        }
        if (!empty($p['linkdomain'])) {
            $text[] = $this->i18n('cdn') . ': <code>' . htmlspecialchars($p['linkdomain']) . '</code>';
        }
        $ip_count     = ($p['ip_count'] ?? 0) ?: 1;
        $hwidEnabled  = !empty($p['hwid_limit_enabled']);
        $defaultHwids = max(1, (int) (($p['hwid_device_count'] ?? 0) ?: 1));
        $data[] = [
            [
                'text'          => $this->i18n('reset stats'),
                'callback_data' => '/resetXrStats',
            ],
            [
                'text'          => $this->i18n('reset monthly') . ": " . $this->i18n(!empty($p['reset_monthly']) ? 'on' : 'off'),
                'callback_data' => '/switchMonthlyStats',
            ],
            [
                'text'          => $this->i18n('ip limit') . ' ' . (!empty($p['ip_limit']) ? ": {$p['ip_limit']} sec & $ip_count" : $this->i18n('off')),
                'callback_data' => "/setIpLimit",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('hwid limit') . ': ' . $this->i18n($hwidEnabled ? 'on' : 'off') . " ({$defaultHwids})",
                'callback_data' => '/toggleHwidLimit xray',
            ],
            [
                'text'          => $this->i18n('set hwid devices count'),
                'callback_data' => '/setHwidDevices xray',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('main outbound name: ') . ($p['outbound'] ?? 'proxy'),
                'callback_data' => '/mainOutbound',
            ],
            [
                'text'          => $this->i18n('external outbounds') . ' (' . count((array) ($p['externaloutbounds'] ?? [])) . ')',
                'callback_data' => '/xtlsexternal',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('dialer') . ': ' . (!empty($p['hop']) ? $this->hopText($p['hop']) : $this->i18n('off')),
                'callback_data' => '/addHop',
            ],
            [
                'text'          => $this->i18n('cdn') . ': ' . (!empty($p['linkdomain']) ? $p['linkdomain'] : $this->i18n('off')),
                'callback_data' => '/addLinkDomain',
            ],
        ];
        // маршрут серверного ядра: всё в warp / всё в профиль / список / ничего
        $data[] = [
            [
                'text'          => $this->i18n('server routing') . ': ' . $this->xrRouteName($this->xrRoute()),
                'callback_data' => '/xtlsroute',
            ],
        ];
        // счётчики: сколько правил всего добавлено в списки маршрутов и tun-списки
        $rules = 0;
        foreach (['blocklist', 'warplist', 'includelist', 'subnetlist', 'processlist', 'packagelist', 'rulessetlist'] as $k) {
            $rules += count((array) ($p[$k] ?? []));
        }
        $tunRules = count((array) ($p['tunpackage'] ?? [])) + count((array) ($p['tunprocess'] ?? []));
        $data[]   = [
            [
                'text'          => $this->i18n('routes') . ' (' . $rules . ')',
                'callback_data' => "/routes",
            ],
            [
                'text'          => $this->i18n('tun lists') . ' (' . $tunRules . ')',
                'callback_data' => "/tun",
            ],
            [
                'text'          => $this->i18n('hosts') . ' (' . count((array) ($p['hosts'] ?? [])) . ')',
                'callback_data' => '/xtlshosts',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('RLTY') . ' ' . (($p['transport'] ?? '') == 'Reality' ? $this->i18n('on') : $this->i18n('off')),
                'callback_data' => "/changeTransport Reality",
            ],
            [
                'text'          => $this->i18n('WS') . ' ' . (($p['transport'] ?? '') == 'Websocket' ? $this->i18n('on') : $this->i18n('off')),
                'callback_data' => "/changeTransport Websocket",
            ],
            [
                'text'          => $this->i18n('XHTTP') . (($p['transport'] ?? '') == 'xhttp' ? $this->i18n('on') : $this->i18n('off')),
                'callback_data' => "/changeTransport xhttp",
            ],
        ];
        if (($p['transport'] ?? '') == 'Reality') {
            $data[] = [
                [
                    'text'          => $this->i18n('changeFakeDomain'),
                    'callback_data' => "/changeFakeDomain",
                ],
                [
                    'text'          => $this->i18n('selfFakeDomain'),
                    'callback_data' => "/selfFakeDomain",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('v2ray templates'),
                'callback_data' => "/templates v2ray",
            ],
            [
                'text'          => $this->i18n('sing-box templates'),
                'callback_data' => "/templates sing",
            ],
            [
                'text'          => $this->i18n('mihomo templates'),
                'callback_data' => "/templates clash",
            ],
        ];
        // отпечаток uTLS: кнопки-цикл под каждым ядром в одной строке (значения из vless -> fingerprints)
        $data[] = [
            [
                'text'          => '🆅 fp: ' . ($this->fingerprint('v2ray', $p) ?: $this->i18n('default fingerprint')),
                'callback_data' => '/fingerprint v2ray',
            ],
            [
                'text'          => '🆂 fp: ' . ($this->fingerprint('sing', $p) ?: $this->i18n('default fingerprint')),
                'callback_data' => '/fingerprint sing',
            ],
            [
                'text'          => '🅼 fp: ' . ($this->fingerprint('clash', $p) ?: $this->i18n('default fingerprint')),
                'callback_data' => '/fingerprint clash',
            ],
        ];
        // список отпечатков — отдельной строкой, названия пунктов на кнопках
        $data[] = [
            [
                'text'          => $this->i18n('fingerprints') . ' (' . count($this->fingerprints($p)) . ')',
                'callback_data' => '/xtlsfingerprints',
            ],
        ];
        // интервал обновления rule-set'ов, которые бот собирает сам из списков
        $data[] = [
            [
                'text'          => $this->i18n('ruleset interval') . ': ' . $this->rulesetIntervalTime($p),
                'callback_data' => '/rulesetInterval',
            ],
        ];
        $on = $off = 0;
        foreach ($c['inbounds'][0]['settings']['clients'] as $k => $v) {
            if (!empty($v['off'])) {
                $off++;
            } else {
                $on++;
            }
        }
        $type    = !empty($this->getPacConf()['xtlslist']);
        $clients = array_filter($c['inbounds'][0]['settings']['clients'], fn($e) => !$type ? empty($e['off']) : !empty($e['off']));
        uasort($clients, fn($a, $b) => ($a['time'] ?: PHP_INT_MAX) <=> ($b['time'] ?: PHP_INT_MAX));

        $wg  = json_decode(file_get_contents($this->clients), true) ?: [];
        $wg1 = json_decode(file_get_contents($this->clients1), true) ?: [];

        foreach ($wg as $k => $v) {
            $wg_clients[$v['interface']['PrivateKey']] = [
                'container' => '1',
                'name'      => $v['interface']['## name'],
            ];
        }
        foreach ($wg1 as $k => $v) {
            $wg_clients[$v['interface']['PrivateKey']] = [
                'container' => '2',
                'name'      => $v['interface']['## name'],
            ];
        }

        $all     = (int) ceil(count($clients) / $this->limit);
        $page    = min($page, $all - 1);
        $page    = $page == -2 ? $all - 1 : $page;
        $clients = $page != -1 ? array_slice($clients, $page * $this->limit, $this->limit, true) : $clients;
        foreach ($clients as $k => $v) {
            $download = $this->getBytes($st['users'][$k]['global']['download'] + $st['users'][$k]['session']['download']);
            $upload   = $this->getBytes($st['users'][$k]['global']['upload'] + $st['users'][$k]['session']['upload']);
            $time     = !empty($v['time']) ? $this->getTime($v['time']) : '';
            $data[]   = [
                [
                    'text'          => "{$v['email']}" . ($time ? ": $time" : '') . " (↓$download  ↑$upload)" . (!empty($v['awg']) ? " {$wg_clients[$v['awg']]['container']}-{$wg_clients[$v['awg']]['name']}" : '') . (!empty($v['warp']) ? ' warp' : ''),
                    'callback_data' => "/userXr $k",
                ],
            ];
        }
        if ($page != -1 && $all > 1) {
            $data[] = [
                [
                    'text'          => '<<',
                    'callback_data' => "/xray " . ($page - 1 >= 0 ? $page - 1 : $all - 1),
                ],
                [
                    'text'          => ($page + 1) . '/' . $all,
                    'callback_data' => "/xray $page",
                ],
                [
                    'text'          => '>>',
                    'callback_data' => "/xray " . ($page < $all - 1 ? $page + 1 : 0),
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => "/addXrUser",
            ],
            [
                'text'          => $this->i18n('on') . " $on " . (!$type ? "✅" : ''),
                'callback_data' => "/listXr 0",
            ],
            [
                'text'          => $this->i18n('off') . " $off " . ($type ? "✅" : ''),
                'callback_data' => "/listXr 1",
            ],
        ];

        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function routes()
    {
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> routes';
        $p      = $this->getPacConf();
        // счётчики в кнопках: сколько правил/доменов добавлено в каждый список
        $cnt = fn(string $k): int => count((array) ($p[$k] ?? []));

        $data = [
            [[
                'text'          => $this->i18n('block') . ' (' . $cnt('blocklist') . ')',
                'callback_data' => "/xtlsblock",
            ]],
            [[
                'text'          => $this->i18n('server routes') . ' (' . $cnt('warplist') . ')',
                'callback_data' => "/xtlswarp",
            ]],
            [[
                'text'          => "domains (" . $cnt('includelist') . ')',
                'callback_data' => "/xtlsproxy",
            ]],
            [[
                'text'          => "subnet (" . $cnt('subnetlist') . ')',
                'callback_data' => "/xtlssubnet",
            ]],
            [[
                'text'          => 'process (' . $cnt('processlist') . ')',
                'callback_data' => "/xtlsprocess",
            ]],
            [[
                'text'          => 'package (' . $cnt('packagelist') . ')',
                'callback_data' => "/xtlsapp",
            ]],
            [[
                'text'          => $this->i18n('rulesset') . ' (' . $cnt('rulessetlist') . ')',
                'callback_data' => "/xtlsrulesset",
            ]],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/xray",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function tun()
    {
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('tun lists');

        $c = $this->getPacConf();

        $data = [
            [
                [
                    'text'          => $this->i18n('package') . ' (' . count((array) ($c['tunpackage'] ?? [])) . ')',
                    'callback_data' => "/tunpackage",
                ],
                [
                    'text'          => 'mode: ' . $this->i18n(!empty($c['tunpackagemode']) ? 'exclude' : 'include'),
                    'callback_data' => "/tunpackagemode",
                ],
            ],
            [
                [
                    'text'          => $this->i18n('process') . ' (' . count((array) ($c['tunprocess'] ?? [])) . ')',
                    'callback_data' => "/tunprocess",
                ],
                [
                    'text'          => 'mode: ' . $this->i18n(!empty($c['tunprocessmode']) ? 'exclude' : 'include'),
                    'callback_data' => "/tunprocessmode",
                ],
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/xray",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    // новый free-аккаунт WARP: в Telegram пустое сообщение не отправить, поэтому отдельная
    // кнопка с подтверждением (старый аккаунт уходит в .bak, лицензия не переносится)
    public function warpNew()
    {
        $text   = [];
        $text[] = "Menu -> " . $this->i18n('warp') . ' -> ' . $this->i18n('new account');
        $text[] = $this->i18n('warp new note');
        $data   = [
            [
                [
                    'text'          => $this->i18n('yes'),
                    'callback_data' => "/warpNewYes",
                ],
                [
                    'text'          => $this->i18n('back'),
                    'callback_data' => "/warp",
                ],
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text),
            $data,
        );
    }

    public function warpNewYes()
    {
        // пустой ключ = ветка «новый аккаунт» в addWarpPlus (старый аккаунт остаётся в .bak)
        $this->addWarpPlus('');
    }

    public function warpPlus()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter key",
            $this->input['message_id'],
            reply: 'enter key',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'addWarpPlus',
            'args'           => [],
        ];
    }

    public function addWarpPlus($key)
    {
        $c    = $this->getPacConf();
        $chat = $this->input['chat'];
        $key  = trim((string) $key);
        $log  = '';

        $step = function($label, $cmd, $container) use ($chat, &$log) {
            $log .= "$label...";
            $this->sendDraft($chat, 1, $log);
            $res = $this->dockerExec($cmd, $container);
            $out = trim($res['out'] . ($res['err'] ? "\n" . trim($res['err']) : ''));
            $log .= $out ? "\n$out\n" : " ok\n";
            $this->sendDraft($chat, 1, $log);
            return $res['ok']; // true = exit code 0
        };

        // sendMessageDraft closes only when sendMessage is called — send a dummy and delete it;
        // при ошибке показываем накопленный лог, при успехе туннель переподнимет start_wp.sh
        $finish = function($ok = false) use ($chat, &$log) {
            $r = $this->send($chat, '.');
            if (!empty($r['result']['message_id'])) {
                $this->delete($chat, $r['result']['message_id']);
            }
            if ($ok) {
                @touch('/etc/warp/.reconnect');
                $this->warpTraceCache = [];
            } else {
                $this->send($chat, $log);
            }
            $this->warp();
        };

        // профиль не пересоздаём: туннель продолжает работать, пока новый профиль не готов.
        // lock нужен, чтобы супервизор start_wp.sh не переподнимал туннель и не читал
        // недописанный профиль посреди наших команд
        @touch('/etc/warp/.busy');
        try {
            // аккаунт: существующий не трогаем, регистрируем только если его нет
            if (!$step('checking account', 'cd /etc/warp && [ -s wgcf-account.toml ] || timeout 120 wgcf register --accept-tos', 'wp')) {
                $finish();
                return;
            }

            if ($key !== '') {
                // wgcf 2.2.22 (в образе) не знает `update --license-key`: ключ пишем в
                // wgcf-account.toml, update сам привязывает устройство к лицензии
                $setKey = 'cd /etc/warp && if grep -q \'^license_key\' wgcf-account.toml 2>/dev/null; then '
                    . 'sed -i ' . escapeshellarg('s|^license_key.*|license_key = "' . $key . '"|') . ' wgcf-account.toml; '
                    . 'else echo ' . escapeshellarg('license_key = "' . $key . '"') . ' >> wgcf-account.toml; fi';
                if (!$step('setting license key', $setKey, 'wp')) {
                    $finish();
                    return;
                }
                if (!$step('applying license key', 'cd /etc/warp && timeout 120 wgcf update', 'wp')) {
                    $finish();
                    return;
                }
                $c['warp'] = $key;
            } else {
                // пустой ввод = новый free-аккаунт; старую регистрацию убираем в .bak,
                // чтобы вернуть её, если регистрация не удалась
                if (!$step('creating new account', 'cd /etc/warp && mv -f wgcf-account.toml wgcf-account.toml.bak 2>/dev/null; mv -f wgcf-profile.conf wgcf-profile.conf.bak 2>/dev/null; timeout 120 wgcf register --accept-tos', 'wp')) {
                    $this->dockerExec('cd /etc/warp && mv -f wgcf-account.toml.bak wgcf-account.toml 2>/dev/null; mv -f wgcf-profile.conf.bak wgcf-profile.conf 2>/dev/null', 'wp');
                    $finish();
                    return;
                }
                unset($c['warp']);
            }
            $this->setPacConf($c);

            if (!$step('generating profile', 'cd /etc/warp && timeout 120 wgcf generate', 'wp')) {
                $finish();
                return;
            }

            // профиль всегда IPv4-only (в меню так и написано): IPv6 на VPS обычно чёрный.
            // Сам ipv4-профиль собирает супервизор (start_wp.sh) из wgcf-profile.conf — здесь
            // только снимаем DNS (wg-quick не может править resolv.conf) и убираем старую
            // копию, чтобы она пересобралась. Раньше копия собиралась тут же через
            // `grep -v '.*:'`, а wgcf 2.3+ пишет Address и AllowedIPs одной строкой вместе
            // с IPv6 — в итоге профиль оставался вообще без адреса и без AllowedIPs
            if (!$step('preparing ipv4 profile', "sed -i '/^DNS.*=/d' /etc/warp/wgcf-profile.conf; rm -f /etc/warp/wgcf-profile-v4.conf", 'wp')) {
                $finish();
                return;
            }
            // маркер применённого ключа: супервизор не будет повторять wgcf update
            if ($key !== '') {
                @file_put_contents('/etc/warp/.license', $key);
            } else {
                @unlink('/etc/warp/.license');
            }
        } finally {
            @unlink('/etc/warp/.busy');
        }

        $finish(true);
    }

    public function warpStatus()
    {
        // выключенный WARP не должен светиться зелёным по трейсу контейнера: без туннеля
        // curl выходит напрямую и показывает реальный IP сервера, а не warp=on
        if (!empty($this->getPacConf()['warpoff'])) {
            return 'off';
        }
        return preg_match('~warp=(\w+)~', $this->warpTrace(), $m) ? trim($m[1]) : 'off';
    }

    // Трейс WARP через IPv4-литерал: без DNS и без Go-клиента wgcf (он выбирает AAAA и висит,
    // когда IPv6 в туннеле чёрный). Результат кешируем, чтобы меню не ждало сеть каждый рендер.
    public function warpTrace($timeout = 4)
    {
        $timeout = max(2, (int) $timeout);
        if (!empty($this->warpTraceCache['t']) && $this->warpTraceCache['t'] + 60 > time()) {
            return $this->warpTraceCache['v'];
        }
        // warpoff: туннеля нет, трейс показал бы реальный IP сервера вместо WARP
        if (!empty($this->getPacConf()['warpoff']) || !$this->serviceRunning('wp', true)) {
            return '';
        }
        $cmd   = 'timeout ' . ($timeout + 2) . ' sh -c "if command -v curl >/dev/null 2>&1; then '
            . 'curl -4 -s --connect-timeout ' . $timeout . ' --max-time ' . $timeout . ' https://1.1.1.1/cdn-cgi/trace; else '
            . 'wget -q -O - -T ' . $timeout . ' https://1.1.1.1/cdn-cgi/trace; fi"';
        $body  = (string) $this->dockerExecOut($cmd, 'wp');
        $this->warpTraceCache = ['t' => time(), 'v' => $body];
        return $body;
    }

    // ip_limit: уникальные IP на пользователя по access-логу ядра. Файла /logs/xray больше
    // нет — новые строки читаем из лога контейнера xr через docker api (since + метки времени
    // docker), опрашивая его раз в секунду, как раньше файл
    public function analyzeXray()
    {
        $since = gmdate('Y-m-d\TH:i:s.000000000\Z');
        while (true) {
            if (!empty($this->getPacConf()['ip_limit'])) {
                $this->pool = [];
                while (true) {
                    $pac = $this->getPacConf();
                    if (empty($pac['ip_limit'])) {
                        break;
                    }
                    $last = null;
                    foreach (explode("\n", $this->containerLogs('xr', 0, $since, true, false)) as $line) {
                        $line = rtrim($line, "\r");
                        if ($line === '') {
                            continue;
                        }
                        // docker добавляет метку RFC3339Nano в начало строки: снимаем её и
                        // запоминаем, чтобы в следующий раз спросить только новые строки.
                        // since у docker включительный, поэтому строка с этой меткой придёт ещё
                        // раз и обработается повторно — для frequencyAnalyze это безвредно
                        // (уникальные IP считаются по ключу email+ip)
                        if (preg_match('~^(\d{4}-\d{2}-\d{2}T\S+) (.*)$~', $line, $m)) {
                            $last = $m[1];
                            $line = $m[2];
                        }
                        $this->frequencyAnalyze($line, $pac);
                    }
                    if ($last !== null) {
                        $since = $last;
                    }
                    sleep(1);
                }
            }
            sleep(10);
        }
    }

    public function frequencyAnalyze($line, $pac)
    {
        if (!empty($this->pool)) {
            foreach ($this->pool as $i => $j) {
                if (!empty($j['ips'])) {
                    foreach ($j['ips'] as $k => $v) {
                        if ($v + $pac['ip_limit'] < time()) {
                            unset($this->pool[$i]['ips'][$k]);
                        }
                    }
                }
            }
        }
        if (empty(preg_match('~(?<date>.+)\sfrom\s(?<ip>\d+\.\d+\.\d+\.\d+)(?=.+email:\s(?<email>.+))~', $line, $m))) {
            return;
        }
        if (!empty($m['ip']) && !empty($m['email'])) {
            $ip = ip2long($m['ip']);
            if (!empty($this->pool[$m['email']]['ip']) && $this->pool[$m['email']]['ip'] != $ip) {
                $this->pool[$m['email']]['ips'][$ip] = time();
            }
            if (!empty($this->pool[$m['email']]['ips']) && count($this->pool[$m['email']]['ips']) > ($pac['ip_count'] ?: 1)) {
                $xr = $this->getXray();
                foreach ($xr['inbounds'][0]['settings']['clients'] as $k => $v) {
                    if (empty($v['off']) && $v['email'] == $m['email']) {
                        require __DIR__ . '/config.php';
                        foreach ($c['admin'] as $admin) {
                            $this->send($admin, "vless: {$m['email']} limit ip " . count($this->pool[$m['email']]['ips']) . ' > ' . ($pac['ip_count'] ?: 1), button: [[
                                [
                                    'text'          => $this->i18n($c['off'] ? 'off' : 'on'),
                                    'callback_data' => "/switchXr $k",
                                ],
                            ]]);
                        }
                        unset($this->pool[$m['email']]);
                        break;
                    }
                }
            }
            $this->pool[$m['email']]['ip'] = $ip;
        }
    }

    // on/off серверного WARP — только флаг в pac.json: туннелем и microsocks управляет
    // start_wp.sh (проверяет флаг раз в 3 с), поэтому переключение не зависит от docker exec
    // и не может оставить microsocks работать при снятом туннеле (трафик «в warp» уходил бы
    // напрямую через реальный IP сервера)
    public function offWarp()
    {
        $p = $this->getPacConf();
        if (!empty($p['warpoff'])) {
            unset($p['warpoff']);
        } else {
            $p['warpoff'] = 1;
        }
        $this->setPacConf($p);
        $this->warpTraceCache = [];
        $this->warp();
    }

    public function warp()
    {
        $p    = $this->getPacConf();
        $off  = !empty($p['warpoff']);
        // показываем тот профиль, который реально поднят (ipv4 only), а не dual-stack от wgcf
        $c    = @file_get_contents('/etc/warp/wgcf-profile-v4.conf')
            ?: (@file_get_contents('/etc/warp/wgcf-profile.conf') ?: 'not registered');
        $a    = @file_get_contents('/etc/warp/wgcf-account.toml') ?: 'not registered';
        $wpUp = $this->serviceRunning('wp');
        // wgcf trace не используем: Go-клиент выбирает AAAA и висит, если IPv6 в туннеле чёрный
        $status = (!$off && $wpUp) ? trim((string) $this->warpTrace(6)) : '';
        if ($off) {
            $status = $this->i18n('warp disabled');
        } elseif ($status === '') {
            $status = $wpUp ? 'no answer from WARP (timeout)' : $this->i18n('container down');
        }
        // handshake читаем локально, без сети (имя интерфейса = basename профиля, поэтому wg show all)
        $hs    = (!$off && $wpUp) ? trim((string) $this->dockerExecOut('wg show all latest-handshakes 2>/dev/null | head -1', 'wp')) : '';
        $hsMsg = 'none';
        if ($hs !== '' && preg_match('~^(\S+)\s+\S+\s+(\d+)$~', $hs, $m)) {
            $age   = time() - (int) $m[2];
            $hsMsg = $m[1] . ': ' . ($age > 0 ? $age . 's ago' : 'now');
        } elseif ($hs !== '') {
            $hsMsg = $hs;
        }
        // эндпоинт WARP, к которому реально подключён туннель
        $ep = (!$off && $wpUp) ? trim((string) $this->dockerExecOut('wg show all endpoints 2>/dev/null | head -1', 'wp')) : '';

        $text[] = "Menu -> " . $this->i18n('warp');
        $text[] = "enabled: " . $this->i18n($off ? 'off' : 'on');
        $text[] = "status: <pre>{$status}</pre>";
        if (!$off) {
            $text[] = "handshake: <code>{$hsMsg}</code>";
            if ($ep !== '' && preg_match('~^(\S+)\s+\S+\s+(\S+)$~', $ep, $m)) {
                $text[] = "endpoint: <code>{$m[2]}</code>";
            }
        }
        $text[] = "mode: <code>ipv4 only</code>";
        $text[] = "key: <code>" . (empty($p['warp']) ? '-' : $p['warp']) . "</code>";
        $text[] = "<pre>$a</pre>";
        $text[] = "<pre>$c</pre>";
        $text[] = $this->i18n('warp toggle note');
        $text[] = $this->i18n('warp key note');
        $data[] = [
            [
                'text'          => $this->i18n('warp') . ' ' . $this->i18n($off ? 'off' : 'on'),
                'callback_data' => '/offWarp',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('warp generator'),
                'callback_data' => '/warpGen',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('set key'),
                'callback_data' => "/warpPlus",
            ],
            [
                'text'          => $this->i18n('new account'),
                'callback_data' => "/warpNew",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    // генератор независимого WARP-конфига: регистрация в temp-каталоге контейнера wp,
    // серверный /etc/warp и его туннель не трогаем
    public function warpGen()
    {
        $chat = $this->input['chat'];
        $pac  = $this->getPacConf();
        $now  = time();
        $cnt  = (int) ($pac['warpgen_count'] ?? 0);
        if ($now - (int) ($pac['warpgen_time'] ?? 0) > 3600) {
            $cnt = 0;
        }
        // регистрации идут с IP сервера и делят лимиты CF с серверным аккаунтом
        if ($cnt >= 10) {
            $this->send($chat, "@{$this->input['username']} " . $this->i18n('warp generator limit'), $this->input['message_id']);
            $this->warp();
            return;
        }
        $pac['warpgen_count'] = $cnt + 1;
        $pac['warpgen_time']  = $now;
        $this->setPacConf($pac);

        $reg  = $this->warpRegister();
        $node = empty($reg['profile']) ? null : $this->parseWireguardConf($reg['profile']);
        if (empty($node)) {
            $this->send($chat, "@{$this->input['username']} " . $this->i18n('warp generator error'), $this->input['message_id']);
            $this->warp();
            return;
        }
        // reserved (первые 3 байта client_id) нужен части клиентов, в .conf его нет
        $reserved = $this->warpReserved((string) $reg['client']);
        $i1       = $this->warpI1();
        $conf     = $this->warpConfText($node, $i1, $reserved);

        $this->sendFile(
            $chat,
            new CURLStringFile($conf, 'warp-awg-' . date('dmy-Hi') . '.conf', 'text/plain'),
            to: $this->input['message_id'],
        );

        $text   = [];
        $text[] = "Menu -> " . $this->i18n('warp') . ' -> ' . $this->i18n('warp generator');
        $text[] = $this->i18n('warp generator note');
        $text[] = '<pre>' . htmlspecialchars($conf) . '</pre>';
        $data   = [
            [
                [
                    'text'          => $this->i18n('one more'),
                    'callback_data' => '/warpGen',
                ],
            ],
            [
                [
                    'text'          => $this->i18n('back'),
                    'callback_data' => '/warp',
                ],
            ],
        ];
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $text), $data);
    }

    // warp-профиль влесс-пользователя: отдельный аккаунт Cloudflare лежит в самом клиенте
    // xray.json (незнакомые поля клиента ядро игнорирует) и подменяет основной outbound
    // в его клиентских конфигах (см. subscription())
    public function warpUser($i)
    {
        $xray   = $this->getXray();
        $client = $xray['inbounds'][0]['settings']['clients'][$i] ?? [];
        if (empty($client)) {
            $this->xray();
            return;
        }
        $node = !empty($client['warp']) ? $this->parseNode((string) $client['warp']) : null;

        $text[] = "Menu -> " . $this->i18n('xray') . " -> {$client['email']} -> " . $this->i18n('warp profile') . "\n";
        $text[] = $this->i18n(empty($node) ? 'warp profile off' : 'warp profile on');
        if (!empty($node)) {
            $text[] = 'endpoint: <code>' . $node['host'] . ':' . $node['port'] . '</code>';
            $text[] = 'address: <code>' . implode(', ', (array) $node['address']) . '</code>';
            $text[] = 'mtu: <code>' . (int) (($node['mtu'] ?? 0) ?: 1280) . '</code>';
            if (!empty($node['amnezia']['i1'])) {
                $text[] = 'amnezia: <code>jc/s1/s2 = 0, h1-h4 = 1-4</code>';
                $text[] = 'i1: <code>' . htmlspecialchars((string) $node['amnezia']['i1']) . '</code>';
            }
            if (empty($node['reserved'])) {
                $text[] = $this->i18n('warp profile no reserved');
            }
            $text[] = '<pre><code>' . htmlspecialchars((string) $client['warp']) . '</code></pre>';
        }
        $text[] = $this->i18n('warp profile note');

        $data[] = [
            [
                'text'          => $this->i18n(empty($node) ? 'warp generator' : 'regenerate'),
                'callback_data' => "/warpXrGen $i",
            ],
        ];
        if (!empty($node)) {
            $data[] = [
                [
                    'text'          => $this->i18n('delete'),
                    'callback_data' => "/warpXrDel $i",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/userXr $i",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    // тот же генератор, что и в меню warp, но результат пишется в клиента, а не отправляется файлом
    public function warpUserGen($i)
    {
        $xray = $this->getXray();
        if (empty($xray['inbounds'][0]['settings']['clients'][$i])) {
            $this->xray();
            return;
        }
        $pac = $this->getPacConf();
        $now = time();
        $cnt = (int) ($pac['warpgen_count'] ?? 0);
        if ($now - (int) ($pac['warpgen_time'] ?? 0) > 3600) {
            $cnt = 0;
        }
        // регистрации идут с IP сервера и делят лимиты CF с серверным аккаунтом
        if ($cnt >= 10) {
            $this->answer($this->input['callback_id'], $this->i18n('warp generator limit'), true);
            return;
        }
        $pac['warpgen_count'] = $cnt + 1;
        $pac['warpgen_time']  = $now;
        $this->setPacConf($pac);

        $reg  = $this->warpRegister();
        $node = empty($reg['profile']) ? null : $this->parseWireguardConf($reg['profile']);
        if (empty($node)) {
            $this->answer($this->input['callback_id'], $this->i18n('warp generator error'), true);
            return;
        }
        // reserved (первые 3 байта client_id) нужен xray/sing-box/mihomo, в .conf его нет
        $node['reserved'] = $this->warpReserved((string) $reg['client']);
        // amnezia-параметры сохраняем в профиле (маска I1 и заголовки как в .conf генератора):
        // mihomo применит их через amnezia-wg-option, xray/sing-box получат чистый wireguard
        $node['amnezia'] = $this->warpAmnezia();
        $node['proto']   = 'amnezia'; // ссылка в профиле — awg://, как у внешних amnezia-узлов

        $xray['inbounds'][0]['settings']['clients'][$i]['warp'] = $this->wireguardLink($node);
        // рестарт не нужен: ядро это поле не читает, серверный конфиг не меняется
        file_put_contents('/config/xray.json', json_encode($xray, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->warpUser($i);
    }

    // снять warp-профиль: клиентские конфиги снова отдаются с обычным vless outbound'ом
    public function warpUserDel($i)
    {
        $xray = $this->getXray();
        if (!empty($xray['inbounds'][0]['settings']['clients'][$i]['warp'])) {
            unset($xray['inbounds'][0]['settings']['clients'][$i]['warp']);
            file_put_contents('/config/xray.json', json_encode($xray, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $this->warpUser($i);
    }

    // reserved (первые 3 байта client_id): xray/sing-box/mihomo без него обычно не подключаются
    // к WARP, а в .conf от wgcf его нет
    protected function warpReserved(string $client): array
    {
        $raw = base64_decode($client, true);
        if (!is_string($raw) || strlen($raw) < 3) {
            return [];
        }
        return [ord($raw[0]), ord($raw[1]), ord($raw[2])];
    }

    // amnezia-параметры для WARP-профиля: обфускация только signature-пакетом (I1), заголовки
    // WG остаются стандартными (1-4), S/J по нулям — иначе Cloudflare отбросит хендшейк
    protected function warpAmnezia(?array $i1 = null): array
    {
        $i1 = $i1 ?? $this->warpI1();
        return [
            'jc'   => 0,
            'jmin' => 0,
            'jmax' => 0,
            's1'   => 0,
            's2'   => 0,
            'h1'   => 1,
            'h2'   => 2,
            'h3'   => 3,
            'h4'   => 4,
            'i1'   => (string) ($i1[0] ?? ''),
        ];
    }

    // регистрация отдельного аккаунта в контейнере wp: temp-каталог, /etc/warp не трогаем
    protected function warpRegister(): array
    {
        $cmd = 'd=$(mktemp -d /tmp/warpgen.XXXXXX); cd "$d"; '
            . 'out=$(wgcf register --accept-tos 2>&1); rc=$?; '
            . 'if [ $rc -eq 0 ]; then out=$(wgcf generate 2>&1); rc=$?; fi; '
            . 'if [ $rc -ne 0 ]; then echo "===ERROR==="; printf "%s\\n" "$out" | tail -n 5; '
            . 'else echo "===PROFILE==="; cat wgcf-profile.conf; '
            . 'echo "===CLIENT==="; grep -E "^client_id" wgcf-account.toml; fi; '
            . 'cd /; rm -rf "$d"';
        $r   = $this->dockerExec($cmd, 'wp');
        $out = (string) ($r['out'] ?? '');
        if ($out === '' || str_contains($out, '===ERROR===')) {
            return ['profile' => '', 'client' => '', 'error' => trim($out)];
        }
        $profile = $client = '';
        if (preg_match('~===PROFILE===\R(.*?)(?:\R===CLIENT===|$)~s', $out, $m)) {
            $profile = trim($m[1]);
        }
        if (preg_match('~===CLIENT===\R[^\r\n]*?client_id\s*=\s*"?([^"\r\n]+)"?~s', $out, $m)) {
            $client = trim($m[1]);
        }
        return ['profile' => $profile, 'client' => $client, 'error' => ''];
    }

    // маски amnezia (signature-пакеты I1): первая активная, остальные комментариями
    protected function warpI1(): array
    {
        $list = [];
        for ($i = 0; $i < 3; $i++) {
            $hex = '';
            for ($j = 0; $j < 32; $j++) {
                $hex .= sprintf('%02x', random_int(0, 255));
            }
            $list[] = '<b 0x' . $hex . '>';
        }
        return $list;
    }

    // AWG-конфиг для клиента: обфускация только signature-пакетами,
    // заголовки WG остаются стандартными (1-4), иначе Cloudflare не примет хендшейк
    protected function warpConfText(array $n, array $i1, array $reserved = []): string
    {
        $lines = ['[Interface]', 'PrivateKey = ' . $n['private']];
        foreach ((array) $n['address'] as $a) {
            $lines[] = 'Address = ' . $a;
        }
        $lines[] = 'DNS = 1.1.1.1';
        $lines[] = 'MTU = ' . (!empty($n['mtu']) ? (int) $n['mtu'] : 1280);
        $lines[] = '';
        $lines[] = '# amnezia: добавлен только signature-пакет (I1), заголовки WG не меняем —';
        $lines[] = '# H1-H4 остаются 1-4, S/J по нулям, иначе Cloudflare отбросит хендшейк';
        $lines[] = 'Jc = 0';
        $lines[] = 'Jmin = 0';
        $lines[] = 'Jmax = 0';
        $lines[] = 'S1 = 0';
        $lines[] = 'S2 = 0';
        $lines[] = 'H1 = 1';
        $lines[] = 'H2 = 2';
        $lines[] = 'H3 = 3';
        $lines[] = 'H4 = 4';
        $lines[] = 'I1 = ' . ($i1[0] ?? '<b 0x00>');
        $lines[] = '';
        $lines[] = '[Peer]';
        $lines[] = 'PublicKey = ' . $n['public'];
        $lines[] = 'AllowedIPs = 0.0.0.0/0';
        $lines[] = 'AllowedIPs = ::/0';
        $lines[] = 'Endpoint = ' . $n['host'] . ':' . $n['port'];
        $lines[] = 'PersistentKeepalive = 25';
        $lines[] = '';
        $lines[] = '# если DPI режет — попробуйте другую маску (замените I1 выше):';
        $lines[] = '# I1 = ' . ($i1[1] ?? '<b 0x00>');
        $lines[] = '# I1 = ' . ($i1[2] ?? '<b 0x00>');
        $lines[] = '#';
        $lines[] = '# альтернативные эндпоинты:';
        foreach (['162.159.192.1:2408', '162.159.195.1:2408', '188.114.96.1:2408', 'engage.cloudflareclient.com:2408'] as $ep) {
            $lines[] = '# Endpoint = ' . $ep;
        }
        if (!empty($reserved)) {
            $lines[] = '#';
            $lines[] = '# reserved (для mihomo/sing-box): ' . implode(',', $reserved);
        }
        $lines[] = '#';
        $lines[] = '# конфиг одноразовый и независим от серверного WARP — на сервере он не используется';
        return implode("\n", $lines) . "\n";
    }

    public function choiceTemplate($arg)
    {
        $arg = explode('_', $arg);
        $c   = $this->getXray();
        if (!empty($arg[2])) {
            $c['inbounds'][0]['settings']['clients'][$arg[1]]["{$arg[0]}template"] = $arg[2];
        } else {
            unset($c['inbounds'][0]['settings']['clients'][$arg[1]]["{$arg[0]}template"]);
        }
        file_put_contents('/config/xray.json', json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->userXr($arg[1]);
    }

    public function templateUser($type, $i)
    {
        $c         = $this->getXray();
        $pac       = $this->getPacConf();
        $text[]    = "Menu -> " . $this->i18n('xray') . " -> {$c['inbounds'][0]['settings']['clients'][$i]['email']}\n";
        $templates = $pac["{$type}templates"];
        $data[]    = [
            [
                'text'          => 'default',
                'callback_data' => "/choiceTemplate {$type}_$i",
            ],
        ];
        $data[] = [
            [
                'text'          => 'origin',
                'callback_data' => "/choiceTemplate {$type}_{$i}_" . base64_encode('origin'),
            ],
        ];
        foreach ($templates as $k => $v) {
            $data[] = [
                [
                    'text'          => $k,
                    'callback_data' => "/choiceTemplate {$type}_{$i}_" . base64_encode($k),
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/userXr $i",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function userXr($i)
    {
        $xray   = $this->getXray();
        $c      = $xray['inbounds'][0]['settings']['clients'][$i];
        $pac    = $this->getPacConf();
        $domain = $this->getDomain($pac['transport'] != 'Reality');
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash   = $this->getHashBot();

        $devices      = $this->getHwidDevicesByUser($c['id']);
        $hwidEnabled  = !empty($pac['hwid_limit_enabled']) && empty($c['hwid_disabled']);
        $defaultHwid  = max(1, (int) (($pac['hwid_device_count'] ?? 0) ?: 1));
        $hwidLimit    = !empty($c['hwid_limit']) ? (int) $c['hwid_limit'] : $defaultHwid;

        $text[] = "Menu -> " . $this->i18n('xray') . " -> {$c['email']}\n";
        if (file_exists(__DIR__ . '/subscription.php')) {
            $text[] = "<a href='$scheme://{$domain}/pac$hash/sub?id={$c['id']}'>subscription</a>";
        }
        $text[] = "<pre><code>{$this->linkXray($i)}</code></pre>\n";

        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=s&r=v&s={$c['id']}#{$c['email']}'>import://v2rayng</a>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=si&r=si&s={$c['id']}#{$c['email']}'>import://sing-box</a>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=s&r=st&s={$c['id']}#{$c['email']}'>import://streisand</a>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=si&r=h&s={$c['id']}#{$c['email']}'>import://hiddify</a>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=si&r=k&s={$c['id']}#{$c['email']}'>import://karing</a>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=cl&r=c&s={$c['id']}#{$c['email']}'>import://mihomo</a>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=cl&r=rh&s={$c['id']}#{$c['email']}'>import://rabbit-hole</a>";

        $si = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 'si',
            's' => $c['id'],
        ]));
        $xr = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 's',
            's' => $c['id'],
        ]));
        $cl = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 'cl',
            's' => $c['id'],
        ]));

        $text[] = "\nxray config: <pre><code>$xr</code></pre>";
        $text[] = "sing-box config: <pre><code>$si</code></pre>";
        $text[] = "mihomo config: <pre><code>$cl</code></pre>";

        // ссылки на профили внешних аутбаундов (?e=N) отсюда убраны: адрес ведёт на подписку
        // с подменённым основным outbound'ом, и было непонятно, что именно он отдаёт.
        // Профили по-прежнему доступны из xray -> external outbounds.
        if (!empty($c['warp'])) {
            // в клиентских конфигах основной outbound подменён на этот WARP — предупреждаем сразу
            $text[] = $this->i18n('warp profile on');
        }
        $st       = $this->getXrayStats();
        $download = $this->getBytes($st['users'][$i]['global']['download'] + $st['users'][$i]['session']['download']);
        $upload   = $this->getBytes($st['users'][$i]['global']['upload'] + $st['users'][$i]['session']['upload']);
        $data[]   = [
            [
                'text'          => $this->i18n('reset stats') . ": ↓$download  ↑$upload",
                'callback_data' => "/resetXrUser $i",
            ],
        ];
        $data[] = [
            [
                'text'    => $this->i18n('v2ray'),
                'web_app' => ['url' => "https://{$domain}/pac$hash?t=s&s={$c['id']}"]
            ],
            [
                'text'    => $this->i18n('singbox'),
                'web_app' => ['url' => "https://{$domain}/pac$hash?t=si&s={$c['id']}"]
            ],
            [
                'text'    => $this->i18n('mihomo'),
                'web_app' => ['url' => "https://{$domain}/pac$hash?t=cl&s={$c['id']}"]
            ],
        ];
        $data[] = [
            [
                'text'    => $this->i18n('v2ray ⬇️'),
                'callback_data' => "/dw {$i} s",
            ],
            [
                'text'    => $this->i18n('singbox ⬇️'),
                'callback_data' => "/dw {$i} si",
            ],
            [
                'text'    => $this->i18n('mihomo ⬇️'),
                'callback_data' => "/dw {$i} cl",
            ],
        ];
        $data[] = [
            [
                'text'          => !empty($c['time']) ? "timer: " . $this->getTime($c['time']) : $this->i18n('timer'),
                'callback_data' => "/timerXr $i",
            ],
            [
                'text'          => $this->i18n(!empty($c['off']) ? 'off' : 'on'),
                'callback_data' => "/switchXr $i",
            ],
        ];
        $singtemplate  = !empty($c['singtemplate'])
            ? base64_decode($c['singtemplate'])
            : 'default(' . (!empty($pac['singtemplates'][base64_decode($pac['defaultsingtemplate'] ?? '')]) ? base64_decode($pac['defaultsingtemplate']) : 'origin') . ')';
        $v2raytemplate = !empty($c['v2raytemplate'])
            ? base64_decode($c['v2raytemplate'])
            : 'default(' . (!empty($pac['v2raytemplates'][base64_decode($pac['defaultv2raytemplate'] ?? '')]) ? base64_decode($pac['defaultv2raytemplate']) : 'origin') . ')';
        $clashtemplate = !empty($c['clashtemplate'])
            ? base64_decode($c['clashtemplate'])
            : 'default(' . (!empty($pac['clashtemplates'][base64_decode($pac['defaultclashtemplate'] ?? '')]) ? base64_decode($pac['defaultclashtemplate']) : 'origin') . ')';
        $data[]        = [
            [
                'text'          => $this->i18n('v2ray') . ": $v2raytemplate",
                'callback_data' => "/templateUser v2ray $i",
            ],
            [
                'text'          => $this->i18n('singbox') . ": $singtemplate",
                'callback_data' => "/templateUser sing $i",
            ],
            [
                'text'          => $this->i18n('mihomo') . ": $clashtemplate",
                'callback_data' => "/templateUser clash $i",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('qr short'),
                'callback_data' => "/qrXray $i",
            ],
            [
                'text'          => $this->i18n('qr v2ray'),
                'callback_data' => "/qrXray {$i}_1",
            ],
            [
                'text'          => $this->i18n('qr singbox'),
                'callback_data' => "/qrXray {$i}_2",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('hwid limit') . ': ' . ($hwidEnabled ? $hwidLimit : $this->i18n('off')) . ' (' . count($devices) . ')',
                'callback_data' => "/hwidUser $i",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('warp profile') . ': ' . $this->i18n(empty($c['warp']) ? 'off' : 'on'),
                'callback_data' => "/warpXr $i",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('rename'),
                'callback_data' => "/renameXrUser $i",
            ],
            [
                'text'          => $this->i18n('delete'),
                'callback_data' => "/delxr $i",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/xray",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function hwidUser($i, $page = 0)
    {
        $xray   = $this->getXray();
        $client = $xray['inbounds'][0]['settings']['clients'][$i];
        $pac    = $this->getPacConf();

        $devices = $this->getHwidDevicesByUser($client['id']);
        $scope   = $this->getHwidTokenScope($i);
        if (!isset($_SESSION['hwidTokens'])) {
            $_SESSION['hwidTokens'] = [];
        }
        $_SESSION['hwidTokens'][$scope] = [];
        uasort($devices, fn($a, $b) => ($b['time'] ?? 0) <=> ($a['time'] ?? 0));
        $hwids        = array_keys($devices);
        $perPage      = max(1, $this->limit ?: 5);
        $total        = count($hwids);
        $pages        = max(1, (int) ceil($total / $perPage));
        $page         = min(max((int) $page, 0), $pages - 1);
        $hwidsPage    = array_slice($hwids, $page * $perPage, $perPage);
        $defaultHwid  = max(1, (int) (($pac['hwid_device_count'] ?? 0) ?: 1));

        $text[] = "Menu -> " . $this->i18n('xray') . " -> {$client['email']} -> " . $this->i18n('hwid devices');
        $text[] = $this->i18n('hwid notice');
        if (empty($pac['hwid_limit_enabled'])) {
            $status = $this->i18n('off');
        } elseif (!empty($client['hwid_disabled'])) {
            $status = $this->i18n('off');
        } elseif (!empty($client['hwid_limit'])) {
            $status = (int) $client['hwid_limit'];
        } else {
            $status = "default($defaultHwid)";
        }
        $text[] = $this->i18n('hwid limit') . ': ' . $status;
        $text[] = $this->i18n('hwid devices') . ': ' . $total;

        $data[] = [
            [
                'text'          => $this->i18n(!empty($client['hwid_disabled']) ? 'off' : 'on'),
                'callback_data' => "/hwidUserToggle $i",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('set hwid devices count'),
                'callback_data' => "/setHwidUserLimit $i",
            ],
        ];
        if (!empty($client['hwid_limit'])) {
            $data[] = [
                [
                    'text'          => $this->i18n('use default hwid limit'),
                    'callback_data' => "/hwidUserDefault $i",
                ],
            ];
        }

        if ($total == 0) {
            $text[] = $this->i18n('no devices');
        }

        foreach ($hwidsPage as $index => $hwid) {
            $info    = $devices[$hwid];
            $number  = $page * $perPage + $index + 1;
            $details = array_filter([
                $info['device_os'] ?? '',
                $info['os_version'] ?? '',
                $info['device_model'] ?? '',
            ], fn($v) => $v !== '');
            $line = $number . '. <code>' . htmlspecialchars($hwid, ENT_HTML5, 'UTF-8') . '</code>';
            if (!empty($details)) {
                $line .= ' - ' . htmlspecialchars(implode(' ', $details), ENT_HTML5, 'UTF-8');
            }
            if (!empty($info['time'])) {
                $line .= ' (' . date('d.m.Y H:i', $info['time']) . ')';
            }
            $text[] = $line;
            if (!empty($info['user_agent'])) {
                $text[] = 'UA: ' . htmlspecialchars($info['user_agent'], ENT_HTML5, 'UTF-8');
            }
            $token = $this->rememberHwidToken($scope, $hwid);
            $data[] = [
                [
                    'text'          => '🗑 ' . $number,
                    'callback_data' => "/hwidUserDel {$i}_{$page} $token",
                ],
            ];
        }

        if ($pages > 1) {
            $data[] = [
                [
                    'text'          => '<<',
                    'callback_data' => "/hwidUser {$i}_" . ($page - 1 >= 0 ? $page - 1 : $pages - 1),
                ],
                [
                    'text'          => ($page + 1) . '/' . $pages,
                    'callback_data' => "/hwidUser {$i}_$page",
                ],
                [
                    'text'          => '>>',
                    'callback_data' => "/hwidUser {$i}_" . (($page + 1) % $pages),
                ],
            ];
        }

        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/userXr $i",
            ],
        ];

        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function hwidUserToggle($i)
    {
        $xray = $this->getXray();
        if (!empty($xray['inbounds'][0]['settings']['clients'][$i]['hwid_disabled'])) {
            unset($xray['inbounds'][0]['settings']['clients'][$i]['hwid_disabled']);
        } else {
            $xray['inbounds'][0]['settings']['clients'][$i]['hwid_disabled'] = 1;
        }
        file_put_contents('/config/xray.json', json_encode($xray, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->answer($this->input['callback_id'], $this->i18n('hwid notice'), true);
        $this->hwidUser($i);
    }

    public function hwidUserDefault($i)
    {
        $xray = $this->getXray();
        unset($xray['inbounds'][0]['settings']['clients'][$i]['hwid_limit']);
        file_put_contents('/config/xray.json', json_encode($xray, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->hwidUser($i);
    }

    public function setHwidUserLimit($i)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter hwid devices count",
            $this->input['message_id'],
            reply: 'enter hwid devices count',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'saveHwidUserLimit',
            'args'          => [$i],
        ];
    }

    public function saveHwidUserLimit($count, $i)
    {
        $xray = $this->getXray();
        $count = (int) $count;
        if ($count > 0) {
            $xray['inbounds'][0]['settings']['clients'][$i]['hwid_limit'] = $count;
        } else {
            unset($xray['inbounds'][0]['settings']['clients'][$i]['hwid_limit']);
        }
        file_put_contents('/config/xray.json', json_encode($xray, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->send($this->input['chat'], $this->i18n('hwid notice'), $this->input['message_id']);
        $this->hwidUser($i);
    }

    public function hwidUserDel($i, $page, $hwid)
    {
        $xray = $this->getXray();
        $uid    = $xray['inbounds'][0]['settings']['clients'][$i]['id'];
        $scope  = $this->getHwidTokenScope($i);
        $decoded = $this->resolveHwidToken($scope, $hwid);
        if ($decoded !== '') {
            $this->deleteHwidDevice($uid, $decoded);
        }
        $this->hwidUser($i, $page);
    }

    public function getDomain($cdn = false)
    {
        $c = $this->getPacConf();
        if ($cdn && !empty($c['linkdomain'])) {
            return $c['linkdomain'];
        }
        return ($c['domain'] ?? '') ?: $this->ip;
    }

    public function sub()
    {
        $xr     = $this->getXray();
        $pac    = $this->getPacConf();
        $st     = $this->getXrayStats();
        $domain = $_GET['cdn'] ?: ($_SERVER['SERVER_NAME'] ?: $this->getDomain($pac['transport'] != 'Reality'));
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash   = $this->getHashBot();
        $flag   = true;
        $client = null;
        foreach ($xr['inbounds'][0]['settings']['clients'] as $k => $v) {
            if ($v['id'] == $_GET['id']) {
                if (empty($v['off'])) {
                    $flag = false;
                }
                $uid    = $v['id'];
                $email  = $v['email'];
                $expire = $v['time'] ?? null;
                $client = $v;
                break;
            }
        }
        if (!$flag && !$this->processHwidRequest($client)) {
            exit;
        }
        $suburl   = "<a href='$scheme://{$domain}/pac$hash/sub?id={$uid}'>subscription</a>";
        $download = $this->getBytes($st['users'][$k]['global']['download'] + $st['users'][$k]['session']['download']);
        $upload   = $this->getBytes($st['users'][$k]['global']['upload'] + $st['users'][$k]['session']['upload']);
        $singbox  = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 'si',
            's' => $uid,
        ]));
        $xray = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 's',
            's' => $uid,
        ]));
        $clash = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 'cl',
            's' => $uid,
        ]));
        $vless   = $this->linkXray($k);
        $_GET['s'] = $uid;
        foreach ([
          'xray'    => 's',
          'singbox' => 'si',
          'clash'   => 'cl'
        ] as $k     => $v) {
            $_GET['t'] = $v;
            $configs[$k] = $this->subscription(1);
        }
        require __DIR__ . '/subscription.php';
    }

    public function parseVlessLink(string $link)
    {
        $link = trim($link);
        if (!preg_match('~^vless://~i', $link)) {
            return null;
        }
        $parts = parse_url($link);
        if (empty($parts['scheme']) || empty($parts['host']) || empty($parts['user'])) {
            return null;
        }
        $uuid = urldecode($parts['user']);
        if (empty($uuid)) {
            return null;
        }
        $q      = [];
        parse_str($parts['query'] ?? '', $q);
        $asBool = fn($v) => in_array(strtolower((string) $v), ['1', 'true', 'yes'], true);
        $n      = [
            'proto'      => 'vless',
            'uuid'       => $uuid,
            'host'       => $parts['host'],
            'port'       => (int) ($parts['port'] ?? 443),
            'flow'       => (string) ($q['flow'] ?? ''),
            'security'   => strtolower((string) ($q['security'] ?? 'none')),
            'encryption' => (string) ($q['encryption'] ?? 'none'),
            'network'    => strtolower((string) ($q['type'] ?? 'tcp')),
            'sni'        => (string) ($q['sni'] ?? ($q['peer'] ?? '')),
            'fp'         => (string) ($q['fp'] ?? 'chrome'),
            'pbk'        => (string) ($q['pbk'] ?? ''),
            'sid'        => (string) ($q['sid'] ?? ''),
            'spx'        => (string) ($q['spx'] ?? ''),
            'path'       => (string) ($q['path'] ?? ''),
            'headerhost' => (string) ($q['host'] ?? ''),
            'service'    => (string) ($q['serviceName'] ?? ''),
            'mode'       => (string) ($q['mode'] ?? ''),
            'alpn'       => array_values(array_filter(array_map('trim', explode(',', (string) ($q['alpn'] ?? ''))))),
            'insecure'   => $asBool($q['allowInsecure'] ?? ($q['insecure'] ?? 0)),
        ];
        if (empty($n['port']) || !in_array($n['network'], ['tcp', 'ws', 'grpc', 'xhttp'], true)) {
            return null;
        }
        if (!in_array($n['security'], ['tls', 'reality'], true)) {
            return null;
        }
        if ($n['security'] === 'reality' && (empty($n['pbk']) || empty($n['sni']))) {
            return null;
        }
        if (empty($n['sni'])) {
            $n['sni'] = $n['headerhost'] ?: $n['host'];
        }
        return $n;
    }

    // wireguard:// | wg:// | awg:// | amnezia:// | amneziawg://
    // ключ@host:port?publickey=...&address=10.0.0.2/32[&psk=..][&mtu=..][&reserved=0,0,0][&jc=..&s1=..&h1=..]
    // разбираем вручную: base64-ключи содержат '/' и '+', на которых parse_url/parse_str ломаются
    public function parseWireguardLink(string $link)
    {
        $link = trim($link);
        if (!preg_match('~^(wireguard|wg|awg|amnezia|amneziawg)://([^@]+)@([^/?]+)(?:\?([^#]*))?(?:#.*)?$~i', $link, $m)) {
            return null;
        }
        $private = rawurldecode($m[2]);
        $host    = '';
        $port    = 0;
        if (preg_match('~^\[(.+)\]:(\d+)$~', $m[3], $hp)) {
            $host = $hp[1];
            $port = (int) $hp[2];
        } elseif (preg_match('~^([^:]+):(\d+)$~', $m[3], $hp)) {
            $host = $hp[1];
            $port = (int) $hp[2];
        }
        if ($host === '' || empty($port)) {
            return null;
        }
        // rawurldecode, а не parse_str: '+' в значениях должен остаться плюсом
        $q = [];
        foreach (explode('&', $m[4] ?? '') as $pair) {
            if ($pair === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $q[rawurldecode($k)] = rawurldecode($v);
        }
        $pick = function (array $keys) use ($q) {
            foreach ($keys as $k) {
                if (isset($q[$k]) && $q[$k] !== '') {
                    return (string) $q[$k];
                }
            }
            return '';
        };
        $address = $pick(['address', 'ip', 'local_address', 'local-address']);
        $reserved = $pick(['reserved']);
        $n       = [
            'proto'     => 'wireguard',
            'private'   => $private,
            'host'      => $host,
            'port'      => $port,
            'public'    => $pick(['publickey', 'publicKey', 'public_key', 'peer', 'peer_public_key', 'peerPublicKey']),
            'address'   => $address === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $address)))),
            'psk'       => $pick(['psk', 'presharedkey', 'preshared_key', 'pre_shared_key', 'pre-shared-key']),
            'mtu'       => (int) $pick(['mtu']),
            'keepalive' => (int) $pick(['keepalive', 'persistentkeepalive', 'persistent_keepalive']),
            'reserved'  => $reserved === '' ? [] : array_values(array_map('intval', array_filter(array_map('trim', explode(',', $reserved)), fn($v) => $v !== ''))),
            'amnezia'   => [],
        ];
        foreach (['jc', 'jmin', 'jmax', 's1', 's2', 's3', 's4', 'h1', 'h2', 'h3', 'h4'] as $k) {
            $v = $pick([$k]);
            if ($v !== '') {
                $n['amnezia'][$k] = (int) $v;
            }
        }
        $i1 = $pick(['i1']);
        if ($i1 !== '') {
            $n['amnezia']['i1'] = $i1;
        }
        // amnezia: либо схема awg/amnezia, либо присутствуют её параметры
        if (in_array(strtolower($m[1]), ['awg', 'amnezia', 'amneziawg'], true) || !empty($n['amnezia'])) {
            $n['proto'] = 'amnezia';
        }
        if ($n['private'] === '' || $n['public'] === '' || empty($n['address'])) {
            return null;
        }
        return $n;
    }

    // общий конструктор узла wireguard/amnezia из «сырых» полей (conf/json)
    public function wireguardNode(array $raw): ?array
    {
        $address = [];
        foreach (explode(',', (string) ($raw['address'] ?? '')) as $a) {
            $a = trim($a);
            if ($a === '') {
                continue;
            }
            if (!str_contains($a, '/')) {
                $a .= str_contains($a, ':') ? '/128' : '/32';
            }
            $address[] = $a;
        }
        $host = '';
        $port = 0;
        if (preg_match('~^\[(.+)\]:(\d+)$~', trim((string) ($raw['endpoint'] ?? '')), $m) || preg_match('~^([^:]+):(\d+)$~', trim((string) ($raw['endpoint'] ?? '')), $m)) {
            $host = $m[1];
            $port = (int) $m[2];
        }
        $amnezia = [];
        foreach ((array) ($raw['amnezia'] ?? []) as $k => $v) {
            $k = strtolower((string) $k);
            if ($v === '' || $v === null) {
                continue;
            }
            $amnezia[$k] = ctype_digit((string) $v) ? (int) $v : (string) $v;
        }
        $reserved = $raw['reserved'] ?? [];
        if (is_string($reserved)) {
            $reserved = $reserved === '' ? [] : array_map('intval', array_filter(array_map('trim', explode(',', $reserved)), fn($v) => $v !== ''));
        }
        if ($host === '' || empty($port) || empty($address) || empty($raw['private']) || empty($raw['public'])) {
            return null;
        }
        return [
            'proto'     => empty($amnezia) ? 'wireguard' : 'amnezia',
            'private'   => (string) $raw['private'],
            'host'      => $host,
            'port'      => $port,
            'public'    => (string) $raw['public'],
            'address'   => $address,
            'psk'       => (string) ($raw['psk'] ?? ''),
            'mtu'       => (int) ($raw['mtu'] ?? 0),
            'keepalive' => (int) ($raw['keepalive'] ?? 0),
            'reserved'  => array_values((array) $reserved),
            'amnezia'   => $amnezia,
        ];
    }

    // полный конфиг wg-quick / AmneziaWG (.conf) → узел
    public function parseWireguardConf(string $text): ?array
    {
        $text = trim($text);
        if ($text === '' || !preg_match('~\[\s*interface\s*\]~i', $text)) {
            return null;
        }
        $sec = [];
        $cur = '';
        foreach (preg_split('~\R~u', $text) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }
            if (preg_match('~^\[\s*([a-z ]+?)\s*\]$~i', $line, $m)) {
                $cur          = strtolower(trim($m[1]));
                $sec[$cur]    = $sec[$cur] ?? [];
                continue;
            }
            if ($cur === '' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $k       = strtolower(trim($k));
            $v       = trim($v);
            // address/dns/allowedips могут идти несколькими строками (IPv4 + IPv6)
            if (in_array($k, ['address', 'dns', 'allowedips'], true) && !empty($sec[$cur][$k])) {
                $sec[$cur][$k] .= ', ' . $v;
                continue;
            }
            $sec[$cur][$k] = $v;
        }
        $if   = $sec['interface'] ?? [];
        $peer = $sec['peer'] ?? [];
        $am   = [];
        foreach (['jc', 'jmin', 'jmax', 's1', 's2', 's3', 's4', 'h1', 'h2', 'h3', 'h4', 'i1'] as $k) {
            if (isset($if[$k]) && $if[$k] !== '') {
                $am[$k] = $if[$k];
            }
        }
        return $this->wireguardNode([
            'private'   => $if['privatekey'] ?? '',
            'public'    => $peer['publickey'] ?? '',
            'address'   => $if['address'] ?? '',
            'endpoint'  => $peer['endpoint'] ?? '',
            'psk'       => $peer['presharedkey'] ?? '',
            'mtu'       => $if['mtu'] ?? '',
            'keepalive' => $peer['persistentkeepalive'] ?? '',
            'reserved'  => $if['reserved'] ?? '',
            'amnezia'   => $am,
        ]);
    }

    // JSON из AmneziaVPN (в т.ч. вложенный last_config) → узел
    public function parseWireguardJson(string $text): ?array
    {
        $text = trim($text);
        if ($text === '' || $text[0] !== '{') {
            return null;
        }
        $j = json_decode($text, true);
        if (!is_array($j)) {
            return null;
        }
        foreach (($j['containers'] ?? []) as $c) {
            if (!is_array($c)) {
                continue;
            }
            foreach (['awg', 'amnezia', 'wireguard', 'wg'] as $k) {
                if (!empty($c[$k]['last_config'])) {
                    $inner = json_decode((string) $c[$k]['last_config'], true);
                    if (is_array($inner)) {
                        $j = $inner;
                        break 2;
                    }
                }
            }
        }
        $norm = [];
        foreach ($j as $k => $v) {
            if (!is_array($v)) {
                $norm[strtolower((string) $k)] = $v;
            }
        }
        $pick = function (array $keys) use ($norm) {
            foreach ($keys as $k) {
                $k = strtolower($k);
                if (isset($norm[$k]) && $norm[$k] !== '') {
                    return (string) $norm[$k];
                }
            }
            return '';
        };
        $am = [];
        foreach (['jc', 'jmin', 'jmax', 's1', 's2', 's3', 's4', 'h1', 'h2', 'h3', 'h4', 'i1'] as $k) {
            $v = $pick([$k]);
            if ($v !== '') {
                $am[$k] = $v;
            }
        }
        $server = $pick(['server_host', 'server', 'host']);
        $port   = $pick(['server_port', 'port']);
        return $this->wireguardNode([
            'private'   => $pick(['client_priv_key', 'private_key', 'privatekey']),
            'public'    => $pick(['server_pub_key', 'public_key', 'publickey']),
            'address'   => $pick(['client_ip', 'address', 'ip']),
            'endpoint'  => $pick(['endpoint']) ?: ($server !== '' && $port !== '' ? "$server:$port" : ''),
            'psk'       => $pick(['psk_key', 'psk', 'preshared_key']),
            'mtu'       => $pick(['mtu']),
            'keepalive' => $pick(['keepalive', 'persistent_keepalive']),
            'reserved'  => $pick(['reserved']),
            'amnezia'   => $am,
        ]);
    }

    // узел wireguard/amnezia → каноническая ссылка (ключи и значения url-кодируются)
    public function wireguardLink(array $n): string
    {
        $q = [
            'publickey' => (string) $n['public'],
            'address'   => implode(',', (array) $n['address']),
        ];
        if (!empty($n['psk'])) {
            $q['psk'] = (string) $n['psk'];
        }
        if (!empty($n['mtu'])) {
            $q['mtu'] = (string) $n['mtu'];
        }
        if (!empty($n['keepalive'])) {
            $q['keepalive'] = (string) $n['keepalive'];
        }
        if (!empty($n['reserved'])) {
            $q['reserved'] = implode(',', (array) $n['reserved']);
        }
        foreach ((array) ($n['amnezia'] ?? []) as $k => $v) {
            $q[strtolower((string) $k)] = (string) $v;
        }
        $query = [];
        foreach ($q as $k => $v) {
            $query[] = rawurlencode((string) $k) . '=' . rawurlencode($v);
        }
        $host = str_contains((string) $n['host'], ':') ? '[' . trim((string) $n['host'], '[]') . ']' : (string) $n['host'];
        $scheme = ($n['proto'] ?? '') === 'amnezia' ? 'awg' : 'wireguard';
        return $scheme . '://' . rawurlencode((string) $n['private']) . '@' . $host . ':' . (int) $n['port'] . '?' . implode('&', $query);
    }

    // вставленный текст → каноническая ссылка (полный конфиг тоже принимается)
    public function normalizeOutbound(string $text): ?string
    {
        $text = trim($text);
        $node = $this->parseNode($text);
        if (empty($node)) {
            return null;
        }
        if (preg_match('~^(vless|wireguard|wg|awg|amnezia|amneziawg)://~i', $text)) {
            return $text;
        }
        return (($node['proto'] ?? 'vless') === 'vless') ? $text : $this->wireguardLink($node);
    }

    // vless-ссылка | wireguard/amnezia-ссылка | полный конфиг (.conf / json)
    public function parseNode(string $text)
    {
        if (!empty($node = $this->parseVlessLink($text))) {
            return $node;
        }
        if (!empty($node = $this->parseWireguardLink($text))) {
            return $node;
        }
        return $this->parseWireguardConf($text) ?? $this->parseWireguardJson($text);
    }

    // отпечатки uTLS: свой список задаётся в vless -> fingerprints, у каждого клиентского
    // ядра свой выбор (кнопка-цикл в меню vless). Пустой список = стандартный набор.
    public function fingerprints(?array $pac = null): array
    {
        $pac  = $pac ?? $this->getPacConf();
        $list = [];
        foreach ((array) ($pac['fingerprints'] ?? []) as $v) {
            $v = trim((string) $v);
            if ($v !== '' && !in_array($v, $list, true)) {
                $list[] = $v;
            }
        }
        return $list ?: ['chrome', 'firefox', 'safari', 'ios', 'android', 'edge', '360', 'qq', 'random', 'randomized'];
    }

    // выбранный отпечаток ядра (типы как у подписок: v2ray | sing | clash) или ''.
    // Пустое значение = «не трогать конфиг»: ничего не задано или пункт удалили —
    // панель оставляет отпечаток из шаблона (config/*.json или пользовательского)
    public function fingerprint(string $type, ?array $pac = null): string
    {
        $pac = $pac ?? $this->getPacConf();
        $val = (string) ($pac['fingerprint'][$type] ?? '');
        return in_array($val, $this->fingerprints($pac), true) ? $val : '';
    }

    // кнопка-цикл под ядром: «конфиг» (не трогать) -> список отпечатков -> «конфиг»
    public function fingerprintNext(string $type)
    {
        if (!in_array($type, ['v2ray', 'sing', 'clash'], true)) {
            return;
        }
        $pac  = $this->getPacConf();
        $opts = array_merge([''], $this->fingerprints($pac));
        $cur  = $this->fingerprint($type, $pac);
        $i    = array_search($cur, $opts, true);
        $next = $opts[($i === false ? 0 : $i + 1) % max(1, count($opts))];
        if ($next === '') {
            unset($pac['fingerprint'][$type]);
        } else {
            $pac['fingerprint'][$type] = $next;
        }
        $this->setPacConf($pac);
        $this->xray();
    }

    // раздел vless -> fingerprints: список для кнопок-циклов (add / delete / reset)
    public function xtlsfingerprints($page = 0)
    {
        $pac    = $this->getPacConf();
        $list   = $this->fingerprints($pac);
        $text[] = "Menu -> " . $this->i18n('xray') . ' -> ' . $this->i18n('fingerprints');
        if (empty($pac['fingerprints'])) {
            $text[] = $this->i18n('fingerprints default');
        }
        $text[] = $this->i18n('fingerprints note');
        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => '/fingerprintAdd',
            ],
            [
                'text'          => $this->i18n('reset'),
                'callback_data' => '/fingerprintDefault',
            ],
        ];
        if (!empty($list)) {
            $all   = (int) ceil(count($list) / $this->limit);
            $page  = min($page, $all - 1);
            $page  = $page < 0 ? $all - 1 : $page;
            $slice = array_slice($list, $page * $this->limit, $this->limit, true);
            foreach ($slice as $idx => $value) {
                $text[] = '<code>' . htmlspecialchars($value) . '</code>';
                // название на кнопке: по одним номерам непонятно, что удаляешь
                $name = mb_strlen($value) > 24 ? mb_substr($value, 0, 23) . '…' : $value;
                $data[] = [
                    [
                        'text'          => '🗑 ' . $name,
                        'callback_data' => '/fingerprintDel ' . $idx . ' ' . $page,
                    ],
                ];
            }
            if ($all > 1) {
                $data[] = [
                    [
                        'text'          => '<<',
                        'callback_data' => "/xtlsfingerprints " . ($page - 1 >= 0 ? $page - 1 : $all - 1),
                    ],
                    [
                        'text'          => ($page + 1) . '/' . $all,
                        'callback_data' => "/xtlsfingerprints $page",
                    ],
                    [
                        'text'          => '>>',
                        'callback_data' => "/xtlsfingerprints " . ($page < $all - 1 ? $page + 1 : 0),
                    ],
                ];
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/xray",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function fingerprintAdd()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} " . $this->i18n('enter fingerprints'),
            $this->input['message_id'],
            reply: $this->i18n('enter fingerprints'),
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'fingerprintSave',
            'args'           => [],
        ];
    }

    public function fingerprintSave($text)
    {
        $pac  = $this->getPacConf();
        // работаем по текущему набору: на дефолтном списке первое добавление его фиксирует
        $list = $this->fingerprints($pac);
        $added = 0;
        foreach (preg_split('~[\s,;]+~u', (string) $text, -1, PREG_SPLIT_NO_EMPTY) as $value) {
            $value = strtolower(trim($value));
            if (!preg_match('~^[a-z0-9_-]{1,32}$~', $value) || in_array($value, $list, true)) {
                continue;
            }
            $list[] = $value;
            $added++;
        }
        if ($added === 0) {
            $this->send(
                $this->input['chat'],
                "@{$this->input['username']} " . $this->i18n('invalid fingerprints'),
                $this->input['message_id'],
            );
            $this->xtlsfingerprints();
            return;
        }
        $pac['fingerprints'] = array_values($list);
        $this->setPacConf($pac);
        $this->xtlsfingerprints();
    }

    public function fingerprintDel($i, $page = 0)
    {
        $pac  = $this->getPacConf();
        $list = $this->fingerprints($pac);
        if (!isset($list[$i])) {
            $this->xtlsfingerprints($page);
            return;
        }
        $removed = $list[$i];
        unset($list[$i]);
        $pac['fingerprints'] = array_values($list);
        // удалённый отпечаток не должен остаться выбранным у ядра — иначе показывался бы первый
        foreach (['v2ray', 'sing', 'clash'] as $type) {
            if (($pac['fingerprint'][$type] ?? '') === $removed) {
                unset($pac['fingerprint'][$type]);
            }
        }
        $this->setPacConf($pac);
        $this->xtlsfingerprints($page);
    }

    // вернуть стандартный набор и сбросить выбор ядер
    public function fingerprintsDefault()
    {
        $pac = $this->getPacConf();
        unset($pac['fingerprints'], $pac['fingerprint']);
        $this->setPacConf($pac);
        $this->xtlsfingerprints();
    }

    public function hopOutbound(array $n, string $type, string $tag = 'hop')
    {
        // wireguard/amnezia собирается отдельно: vless-билдеры для них не годятся
        if (($n['proto'] ?? 'vless') !== 'vless') {
            return $this->hopOutboundWireguard($n, $type, $tag);
        }
        switch ($type) {
            case 'v2ray':
                return $this->hopOutboundXray($n, $tag);
            case 'sing':
                return $this->hopOutboundSing($n, $tag);
            case 'clash':
                return $this->hopOutboundClash($n, $tag);
        }
    }

    // wireguard/amnezia: mihomo умеет и то и другое, sing-box и xray — только чистый wireguard
    public function hopOutboundWireguard(array $n, string $type, string $tag = 'hop')
    {
        $amnezia = ($n['proto'] ?? '') === 'amnezia';
        $v4      = $v6 = '';
        foreach (($n['address'] ?? []) as $a) {
            $a = (string) $a;
            if (str_contains($a, ':')) {
                $v6 = $v6 ?: $a;
            } else {
                $v4 = $v4 ?: $a;
            }
        }
        switch ($type) {
            case 'clash':
                $proxy = [
                    'name'        => $tag,
                    'type'        => 'wireguard',
                    'server'      => $n['host'],
                    'port'        => $n['port'],
                    'private-key' => $n['private'],
                    'public-key'  => $n['public'],
                    'allowed-ips' => ['0.0.0.0/0', '::/0'],
                    'udp'         => true,
                ];
                if ($v4 !== '') {
                    $proxy['ip'] = preg_replace('~/.*$~', '', $v4);
                }
                if ($v6 !== '') {
                    $proxy['ipv6'] = preg_replace('~/.*$~', '', $v6);
                }
                if (!empty($n['psk'])) {
                    $proxy['pre-shared-key'] = $n['psk'];
                }
                if (!empty($n['mtu'])) {
                    $proxy['mtu'] = $n['mtu'];
                }
                if (!empty($n['keepalive'])) {
                    $proxy['persistent-keepalive'] = $n['keepalive'];
                }
                if (!empty($n['reserved'])) {
                    $proxy['reserved'] = $n['reserved'];
                }
                if ($amnezia) {
                    $proxy['amnezia-wg-option'] = $n['amnezia'];
                }
                return $proxy;

            case 'sing':
                if ($amnezia) {
                    return null;
                }
                // sing-box 1.11+: wireguard живёт в endpoints (outbound удалён в 1.13.0)
                $peer = [
                    'address'     => $n['host'],
                    'port'        => $n['port'],
                    'public_key'  => $n['public'],
                    'allowed_ips' => ['0.0.0.0/0', '::/0'],
                ];
                if (!empty($n['psk'])) {
                    $peer['pre_shared_key'] = $n['psk'];
                }
                if (!empty($n['keepalive'])) {
                    $peer['persistent_keepalive_interval'] = $n['keepalive'];
                }
                if (!empty($n['reserved'])) {
                    $peer['reserved'] = array_values((array) $n['reserved']);
                }
                $out = [
                    'type'        => 'wireguard',
                    'tag'         => $tag,
                    'address'     => array_values((array) $n['address']),
                    'private_key' => $n['private'],
                    'peers'       => [$peer],
                ];
                if (!empty($n['mtu'])) {
                    $out['mtu'] = $n['mtu'];
                }
                return $out;

            case 'v2ray':
                if ($amnezia) {
                    return null;
                }
                $peer = [
                    'publicKey'  => $n['public'],
                    'endpoint'   => $n['host'] . ':' . $n['port'],
                    'allowedIPs' => ['0.0.0.0/0', '::/0'],
                ];
                if (!empty($n['psk'])) {
                    $peer['preSharedKey'] = $n['psk'];
                }
                if (!empty($n['keepalive'])) {
                    $peer['keepAlive'] = $n['keepalive'];
                }
                $settings = [
                    'secretKey' => $n['private'],
                    'address'   => array_values((array) $n['address']),
                    'peers'     => [$peer],
                ];
                if (!empty($n['mtu'])) {
                    $settings['mtu'] = $n['mtu'];
                }
                if (!empty($n['reserved'])) {
                    $settings['reserved'] = array_values((array) $n['reserved']);
                }
                return [
                    'tag'      => $tag,
                    'protocol' => 'wireguard',
                    'settings' => $settings,
                ];
        }
    }

    public function hopOutboundXray(array $n, string $tag = 'hop'): array
    {
        $user = [
            'id'         => $n['uuid'],
            'encryption' => $n['encryption'] ?: 'none',
        ];
        if (!empty($n['flow'])) {
            $user['flow'] = $n['flow'];
        }
        $stream = [
            'network'  => $n['network'],
            'security' => $n['security'],
        ];
        switch ($n['network']) {
            case 'ws':
                $stream['wsSettings'] = ['path' => $n['path'] ?: '/'];
                if (!empty($n['headerhost'])) {
                    $stream['wsSettings']['host'] = $n['headerhost'];
                }
                break;
            case 'grpc':
                $stream['grpcSettings'] = ['serviceName' => $n['service']];
                break;
            case 'xhttp':
                $stream['xhttpSettings'] = ['path' => $n['path'] ?: '/', 'mode' => $n['mode'] ?: 'auto'];
                if (!empty($n['headerhost'])) {
                    $stream['xhttpSettings']['host'] = $n['headerhost'];
                }
                break;
        }
        switch ($n['security']) {
            case 'reality':
                $stream['realitySettings'] = [
                    'serverName'  => $n['sni'] ?: $n['host'],
                    'fingerprint' => $n['fp'] ?: 'chrome',
                    'publicKey'   => $n['pbk'],
                    'shortId'     => $n['sid'],
                    'spiderX'     => $n['spx'],
                ];
                break;
            case 'tls':
                $stream['tlsSettings'] = [
                    'serverName'    => $n['sni'] ?: $n['host'],
                    'fingerprint'   => $n['fp'] ?: 'chrome',
                    'allowInsecure' => $n['insecure'],
                ];
                if (!empty($n['alpn'])) {
                    $stream['tlsSettings']['alpn'] = $n['alpn'];
                }
                break;
        }
        return [
            'tag'            => $tag,
            'protocol'       => 'vless',
            'settings'       => [
                'vnext' => [
                    [
                        'address' => $n['host'],
                        'port'    => $n['port'],
                        'users'   => [$user],
                    ],
                ],
            ],
            'streamSettings' => $stream,
        ];
    }

    public function hopOutboundSing(array $n, string $tag = 'hop'): array
    {
        $out = [
            'type'        => 'vless',
            'tag'         => $tag,
            'server'      => $n['host'],
            'server_port' => $n['port'],
            'uuid'        => $n['uuid'],
        ];
        if (!empty($n['flow'])) {
            $out['flow'] = $n['flow'];
        }
        if (in_array($n['security'], ['tls', 'reality'], true)) {
            $tls = [
                'enabled'     => true,
                'server_name' => $n['sni'] ?: $n['host'],
                'insecure'    => $n['insecure'],
            ];
            if (!empty($n['fp'])) {
                $tls['utls'] = ['enabled' => true, 'fingerprint' => $n['fp']];
            }
            if (!empty($n['alpn'])) {
                $tls['alpn'] = $n['alpn'];
            }
            if ($n['security'] === 'reality') {
                $tls['reality'] = [
                    'enabled'    => true,
                    'public_key' => $n['pbk'],
                    'short_id'   => $n['sid'],
                ];
            }
            $out['tls'] = $tls;
        }
        if ($n['network'] !== 'tcp') {
            $transport = ['type' => $n['network']];
            switch ($n['network']) {
                case 'ws':
                    if (!empty($n['path'])) {
                        $transport['path'] = $n['path'];
                    }
                    if (!empty($n['headerhost'])) {
                        $transport['headers'] = ['Host' => $n['headerhost']];
                    }
                    break;
                case 'grpc':
                    $transport['service_name'] = $n['service'];
                    break;
                case 'xhttp':
                    if (!empty($n['path'])) {
                        $transport['path'] = $n['path'];
                    }
                    if (!empty($n['headerhost'])) {
                        $transport['host'] = $n['headerhost'];
                    }
                    if (!empty($n['mode'])) {
                        $transport['mode'] = $n['mode'];
                    }
                    break;
            }
            $out['transport'] = $transport;
        }
        return $out;
    }

    public function hopOutboundClash(array $n, string $tag = 'hop'): array
    {
        $proxy = [
            'name'    => $tag,
            'type'    => 'vless',
            'server'  => $n['host'],
            'port'    => $n['port'],
            'uuid'    => $n['uuid'],
            'network' => $n['network'],
            'udp'     => true,
        ];
        if (!empty($n['flow'])) {
            $proxy['flow'] = $n['flow'];
        }
        if (in_array($n['security'], ['tls', 'reality'], true)) {
            $proxy['tls']                = true;
            $proxy['servername']         = $n['sni'] ?: $n['host'];
            $proxy['client-fingerprint'] = $n['fp'] ?: 'chrome';
            if (!empty($n['alpn'])) {
                $proxy['alpn'] = $n['alpn'];
            }
            if ($n['insecure']) {
                $proxy['skip-cert-verify'] = true;
            }
            if ($n['security'] === 'reality') {
                $proxy['reality-opts'] = [
                    'public-key' => $n['pbk'],
                    'short-id'   => $n['sid'],
                ];
            }
        }
        switch ($n['network']) {
            case 'ws':
                $proxy['ws-opts'] = [];
                if (!empty($n['path'])) {
                    $proxy['ws-opts']['path'] = $n['path'];
                }
                if (!empty($n['headerhost'])) {
                    $proxy['ws-opts']['headers'] = ['Host' => $n['headerhost']];
                }
                break;
            case 'grpc':
                $proxy['grpc-opts'] = ['grpc-service-name' => $n['service']];
                break;
            case 'xhttp':
                $proxy['xhttp-opts'] = [];
                if (!empty($n['path'])) {
                    $proxy['xhttp-opts']['path'] = $n['path'];
                }
                if (!empty($n['headerhost'])) {
                    $proxy['xhttp-opts']['host'] = $n['headerhost'];
                }
                if (!empty($n['mode'])) {
                    $proxy['xhttp-opts']['mode'] = $n['mode'];
                }
                break;
        }
        return $proxy;
    }

    // диалер вешается на основной outbound, внешние аутбаунды добавляются в конец списка.
    // плейсхолдеры в шаблонах больше не нужны: всё зависит от наличия/включённости в настройках
    public function applyOutbounds(array $c, ?int $index, array $pac, string $type, string $mode): array
    {
        $key  = $mode == 'cl' ? 'proxies' : 'outbounds';
        $name = $mode == 'cl' ? 'name' : 'tag';
        // тег основного outbound'а: на него вешается диалер и его подменяет профиль из ?e=
        $main = $index !== null ? (string) ($c[$key][$index][$name] ?? '') : '';

        $hopTag = '';
        if (!empty($pac['hop']) && !empty($hopNode = $this->parseNode($pac['hop']))) {
            $tag = $this->outboundTag($c, $mode, $this->outboundName($hopNode, $pac['hop'], 'hop'));
            if (!empty($hop = $this->hopOutbound($hopNode, $type, $tag))) {
                // в sing-box wireguard теперь endpoint, а не outbound
                if ($mode == 'si' && ($hopNode['proto'] ?? 'vless') !== 'vless') {
                    $c['endpoints'][] = $hop;
                } else {
                    $c[$key][] = $hop;
                }
                $hopTag = $tag;
                if ($index !== null && isset($c[$key][$index])) {
                    $c[$key][$index] = $this->setDialer($c[$key][$index], $mode, $tag);
                }
            }
        }

        $ext    = [];
        $extSel = [];
        $this->extTags = [];
        foreach ($this->extProfiles($pac) as $link) {
            $node = $this->parseNode($link);
            if (empty($node)) {
                continue;
            }
            $name      = $this->outboundName($node, $link, 'ext' . (count($ext) + 1));
            $tag       = $this->outboundTag($c, $mode, $name);
            $endpoint  = $mode == 'si' && ($node['proto'] ?? 'vless') !== 'vless';
            if (empty($out = $this->hopOutbound($node, $type, $tag))) {
                continue;
            }
            // диалер задан — внешние узлы тоже пускаем через него.
            // wireguard/amnezia не цепляем: UDP-туннель через прокси не провести
            if ($hopTag !== '' && !$endpoint) {
                $out = $this->setDialer($out, $mode, $hopTag);
            }
            if ($endpoint) {
                $c['endpoints'][] = $out;
            } else {
                $c[$key][] = $out;
                $extSel[]  = $tag;
            }
            $ext[] = $tag;
            // ключи: и ссылка, и её id — в списках теперь хранится id, старые значения
            // (вся ссылка) продолжают резолвиться по первому ключу
            $this->extTags[$link]              = $tag;
            $this->extTags[$this->extId($link)] = $tag;
        }

        $c = $this->stripPlaceholders($c, $mode);
        if (!empty($extSel) && !empty($pac['extgroup'])) {
            $c = $this->extGroups($c, $mode, $extSel, $main);
        }

        return $c;
    }

    // вешает диалер (цепочку) на outbound
    public function setDialer(array $out, string $mode, string $tag): array
    {
        if ($tag === '') {
            return $out;
        }
        switch ($mode) {
            case 's':
                $out['streamSettings']['sockopt']['dialerProxy'] = $tag;
                break;
            case 'si':
                $out['detour'] = $tag;
                break;
            case 'cl':
                $out['dialer-proxy'] = $tag;
                break;
        }
        return $out;
    }

    public function outboundTag(array $c, string $mode, string $base): string
    {
        $key  = $mode == 'cl' ? 'proxies' : 'outbounds';
        $name = $mode == 'cl' ? 'name' : 'tag';
        $used = array_column($c[$key] ?? [], $name);
        if ($mode == 'si') {
            // в новых sing-box wireguard живёт в endpoints — теги должны быть уникальны и там
            $used = array_merge($used, array_column($c['endpoints'] ?? [], $name));
        }
        $tag  = $base;
        $i    = 1;
        while (in_array($tag, $used, true)) {
            $tag = $base . '-' . (++$i);
        }
        return $tag;
    }

    // имя outbound'а берём из ссылки: #name, иначе домен/ip — чтобы в клиенте было видно, что это
    public function outboundName(array $n, string $link, string $fallback): string
    {
        $name = urldecode((string) parse_url(trim($link), PHP_URL_FRAGMENT));
        if (trim($name) === '') {
            $name = (string) ($n['host'] ?? '');
        }
        // управляющие символы ломают отображение в клиентах
        $name = trim((string) preg_replace('~[\x00-\x1F\x7F]+~u', '', $name));
        if ($name === '') {
            return $fallback;
        }
        return mb_substr($name, 0, 40);
    }

    // добавляет внешние аутбаунды в группы/селектор/балансер, если опция включена
    public function extGroups(array $c, string $mode, array $tags, string $main = ''): array
    {
        switch ($mode) {
            case 'cl':
                foreach ($c['proxy-groups'] ?? [] as $k => $g) {
                    if (empty($g['proxies'])) {
                        continue;
                    }
                    $c['proxy-groups'][$k]['proxies'] = array_values(array_unique(array_merge($g['proxies'], $tags)));
                }
                break;
            case 'si':
                $found = false;
                foreach ($c['outbounds'] ?? [] as $k => $v) {
                    if (empty($v['outbounds']) || !in_array($v['type'] ?? '', ['selector', 'urltest'], true)) {
                        continue;
                    }
                    $c['outbounds'][$k]['outbounds'] = array_values(array_unique(array_merge($v['outbounds'], $tags)));
                    $found = true;
                }
                // в шаблоне нет селектора — создаём его, иначе в sing-box клиентах переключать нечего
                if (!$found && $main !== '') {
                    $c = $this->extSelector($c, $main, $tags);
                }
                break;
            case 's':
                foreach ($c['routing']['balancers'] ?? [] as $k => $b) {
                    if (empty($b['selector'])) {
                        continue;
                    }
                    $c['routing']['balancers'][$k]['selector'] = array_values(array_unique(array_merge($b['selector'], $tags)));
                }
                break;
        }
        return $c;
    }

    // sing-box: селектор из основного outbound'а и внешних; правила переключаем позже
    // (после addRuleSet, иначе rulessetlist перестанет находить правила по outbound)
    public function extSelector(array $c, string $main, array $tags): array
    {
        $tag = $this->outboundTag($c, 'si', 'auto');
        $c['outbounds'][] = [
            'type'      => 'selector',
            'tag'       => $tag,
            'outbounds' => array_values(array_unique(array_merge([$main], $tags))),
            'default'   => $main,
        ];
        $this->extPending = ['main' => $main, 'tag' => $tag];
        return $c;
    }

    // переключает правила шаблона с основного outbound'а на селектор
    public function extRoutes(array $c): array
    {
        if (empty($this->extPending) || empty($this->extPending['main']) || empty($this->extPending['tag'])) {
            return $c;
        }
        $main = (string) $this->extPending['main'];
        $tag  = (string) $this->extPending['tag'];
        $this->extPending = [];
        foreach ($c['route']['rules'] ?? [] as $k => $r) {
            if (($r['outbound'] ?? '') === $main) {
                $c['route']['rules'][$k]['outbound'] = $tag;
            }
        }
        return $c;
    }

    // включённые внешние аутбаунды в порядке списка (они же профили ?e=N)
    public function extProfiles(array $pac): array
    {
        $list = [];
        foreach (array_keys(array_filter($pac['externaloutbounds'] ?? [])) as $link) {
            if (!empty($this->parseNode((string) $link))) {
                $list[] = (string) $link;
            }
        }
        return $list;
    }

    // стабильный короткий id внешнего узла: в списках храним его, а не всю ссылку.
    // 8 hex от sha1 — 13 байт на пункт вместо 200-600 байт ссылки, коллизий на десятках
    // узлов практически нет; id зависит только от самой ссылки, порядок/вкл-выкл не влияют
    public function extId(string $link): string
    {
        return 'ext:' . substr(sha1($link), 0, 8);
    }

    // [id => ссылка] для включённых узлов (в том же порядке, что и extProfiles)
    public function extProfilesById(array $pac): array
    {
        $map = [];
        foreach ($this->extProfiles($pac) as $link) {
            $map[$this->extId($link)] = $link;
        }
        return $map;
    }

    // ссылка узла для значения списка: новый формат ext:<hash> или старая «вся ссылка».
    // пустая строка = узла нет (выключен, удалён или id неизвестен)
    public function extLinkByTarget($value, ?array $byId = null): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }
        if (str_starts_with($value, 'ext:')) {
            $byId = $byId ?? $this->extProfilesById($this->getPacConf());
            return (string) ($byId[$value] ?? '');
        }
        return str_contains($value, '://') ? $value : '';
    }

    // миграция списков со «всей ссылки» на id узла. Идемпотентна: после первого прогона
    // ставит pac['extids'] и на этом всё. Значения, которые не являются ссылкой
    // (true/false/'warp'), не трогает
    public function migrateListTargets(): bool
    {
        $pac = $this->getPacConf();
        if (!empty($pac['extids'])) {
            return false;
        }
        $changed = 0;
        foreach (['includelist', 'subnetlist', 'processlist', 'packagelist', 'warplist'] as $type) {
            foreach ((array) ($pac[$type] ?? []) as $k => $v) {
                if (is_string($v) && $v !== '' && $v !== 'warp' && !str_starts_with($v, 'ext:') && str_contains($v, '://')) {
                    $pac[$type][$k] = $this->extId($v);
                    $changed++;
                }
            }
        }
        $pac['extids'] = 1;
        $this->setPacConf($pac);
        return $changed > 0;
    }

    // значения из списков, у которых выбран внешний узел: [kind => [value => tag]]
    public function listTargets(array $pac): array
    {
        $t   = ['domain' => [], 'ip' => [], 'process' => [], 'package' => []];
        $src = [
            'domain'  => $pac['includelist'] ?? [],
            'ip'      => $pac['subnetlist'] ?? [],
            'process' => $pac['processlist'] ?? [],
            'package' => $pac['packagelist'] ?? [],
        ];
        foreach ($src as $kind => $list) {
            foreach ($list as $value => $target) {
                if (is_string($target) && !empty($this->extTags[$target])) {
                    $t[$kind][(string) $value] = $this->extTags[$target];
                }
            }
        }
        return $t;
    }

    // off -> основной outbound -> внешние узлы (id) -> off
    public function nextListTarget($value, array $ids)
    {
        if (empty($value)) {
            return true;
        }
        if (!is_string($value)) {
            return $ids[0] ?? false;
        }
        // старый формат (вся ссылка) -> id, иначе первое нажатие сбрасывало пункт в off
        if (!str_starts_with($value, 'ext:') && str_contains($value, '://')) {
            $value = $this->extId($value);
        }
        $i = array_search($value, $ids, true);
        return $i === false ? false : ($ids[$i + 1] ?? false);
    }

    // имя узла для значения списка: ext:<hash> (новый формат) или ссылка (старый)
    public function listTargetName($value, ?array $byId = null): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }
        $byId   = $byId ?? $this->extProfilesById($this->getPacConf());
        $legacy = !str_starts_with($value, 'ext:');
        $link   = $this->extLinkByTarget($value, $byId);
        if ($link === '') {
            // узел выключен или удалён: правила по этому пункту не создаются
            return '⚠ ' . $this->i18n('outbound missing');
        }
        $name = $this->outboundName((array) $this->parseNode($link), $link, 'ext');
        // старый формат хранит ссылку целиком — проверяем, что узел ещё включён
        if ($legacy && !in_array($link, $byId, true)) {
            return $name . ' ⚠ ' . $this->i18n('outbound off');
        }
        return $name;
    }

    // xray: домены/подсети с выбранным узлом уезжают в отдельные правила
    public function splitXrayTargets(array $c, array $t): array
    {
        if (empty($t['domain']) && empty($t['ip'])) {
            return $c;
        }
        foreach ($c['routing']['rules'] ?? [] as $k => $rule) {
            foreach (['domain' => 'domain', 'ip' => 'ip'] as $field => $kind) {
                if (empty($rule[$field]) || !is_array($rule[$field])) {
                    continue;
                }
                $stay = $move = [];
                foreach ($rule[$field] as $value) {
                    if (isset($t[$kind][$value])) {
                        $move[$t[$kind][$value]][] = $value;
                    } else {
                        $stay[] = $value;
                    }
                }
                if (empty($move)) {
                    continue;
                }
                $c['routing']['rules'][$k][$field] = $stay;
                foreach ($move as $tag => $values) {
                    $c['routing']['rules'][] = [
                        'type'        => $rule['type'] ?? 'field',
                        'outboundTag' => $tag,
                        $field        => $values,
                    ];
                }
            }
            if (
                empty($c['routing']['rules'][$k]['domain'])
                && empty($c['routing']['rules'][$k]['ip'])
                && empty(array_diff(array_keys($rule), ['type', 'outboundTag', 'domain', 'ip']))
            ) {
                unset($c['routing']['rules'][$k]);
            }
        }
        if (!empty($c['routing']['rules'])) {
            $c['routing']['rules'] = array_values($c['routing']['rules']);
        }
        return $c;
    }

    // sing-box: списки лежат в createruleset — режем и правила, и содержимое rule-set'а
    public function splitSingTargets(array $route, array $t): array
    {
        $map = ['domain_suffix' => 'domain', 'ip_cidr' => 'ip', 'process_name' => 'process', 'package_name' => 'package'];
        $add = [];
        foreach ($route['rules'] ?? [] as $k => $rule) {
            if (empty($rule['createruleset']) || !is_array($rule['createruleset'])) {
                continue;
            }
            foreach ($rule['createruleset'] as $ri => $set) {
                $base = (string) ($set['name'] ?? '');
                if ($base === '') {
                    continue;
                }
                $move = [];
                foreach ($set['rules'] ?? [] as $rj => $r) {
                    foreach ($map as $field => $kind) {
                        if (empty($r[$field]) || !is_array($r[$field])) {
                            continue;
                        }
                        $stay = [];
                        foreach ($r[$field] as $value) {
                            if (isset($t[$kind][$value])) {
                                $move[$t[$kind][$value]][$rj][$field][] = $value;
                            } else {
                                $stay[] = $value;
                            }
                        }
                        if (!empty($stay)) {
                            $route['rules'][$k]['createruleset'][$ri]['rules'][$rj][$field] = $stay;
                        } else {
                            unset($route['rules'][$k]['createruleset'][$ri]['rules'][$rj][$field]);
                        }
                    }
                    if (empty($route['rules'][$k]['createruleset'][$ri]['rules'][$rj])) {
                        unset($route['rules'][$k]['createruleset'][$ri]['rules'][$rj]);
                    }
                }
                if (!empty($route['rules'][$k]['createruleset'][$ri]['rules'])) {
                    $route['rules'][$k]['createruleset'][$ri]['rules'] = array_values($route['rules'][$k]['createruleset'][$ri]['rules']);
                }
                foreach ($move as $tag => $rules) {
                    $add[] = [
                        'addruleset'    => true,
                        'createruleset' => [[
                            'name'     => $this->rulesetName($route, $base, (string) $tag, $add),
                            'rules'    => array_values($rules),
                        ]],
                        'outbound'      => $tag,
                    ];
                }
            }
        }
        if (!empty($add)) {
            $route['rules'] = array_values(array_merge($route['rules'] ?? [], $add));
        }
        return $route;
    }

    // уникальное имя rule-set'а под конкретный внешний узел
    public function rulesetName(array $route, string $base, string $tag, array $add = []): string
    {
        $used = array_column($route['rule_set'] ?? [], 'tag');
        foreach ($add as $v) {
            foreach ($v['createruleset'] ?? [] as $s) {
                $used[] = $s['name'] ?? '';
            }
        }
        $name = $base . '-' . substr(md5($tag), 0, 6);
        $i    = 1;
        $tag2 = $name;
        while (in_array($tag2, $used, true)) {
            $tag2 = $name . '-' . (++$i);
        }
        return $tag2;
    }

    // clash: вырезаем элементы с выбранным узлом из rule-provider'ов и добавляем явные правила
    public function splitClashTargets(array $c, array $t): array
    {
        $extra = [];
        foreach (['process' => 'PROCESS-NAME', 'package' => 'PROCESS-NAME', 'ip' => 'IP-CIDR', 'domain' => 'DOMAIN-SUFFIX'] as $kind => $rule) {
            foreach ($t[$kind] as $value => $tag) {
                $value   = (string) $value;
                $extra[] = [$rule, $kind == 'ip' && !str_contains($value, '/') ? "$value/32" : $value, $tag];
            }
        }
        if (empty($extra)) {
            return $c;
        }
        $c['rules'] = array_values($c['rules'] ?? []);
        $pos = null;
        foreach ($c['rules'] as $k => $v) {
            if (empty($v['list']) || !is_array($v['list'])) {
                continue;
            }
            $stay = [];
            foreach ($v['list'] as $value) {
                if (isset($t['ip'][$value]) || isset($t['domain'][$value]) || isset($t['process'][$value]) || isset($t['package'][$value])) {
                    continue;
                }
                $stay[] = $value;
            }
            $c['rules'][$k]['list'] = $stay;
            // вставляем перед первым не-reject правилом со списком, чтобы block остался первым
            if ($pos === null && !in_array(strtoupper((string) ($v['action'] ?? '')), ['REJECT', 'REJECT-DROP'], true)) {
                $pos = $k;
            }
        }
        if ($pos === null) {
            foreach ($c['rules'] as $k => $v) {
                if (strtoupper((string) ($v['type'] ?? '')) === 'MATCH') {
                    $pos = $k;
                    break;
                }
            }
        }
        array_splice($c['rules'], $pos ?? count($c['rules']), 0, $extra);
        return $c;
    }

    // в шаблонах могли остаться плейсхолдеры прошлых версий (~hop~/~ext~): вычищаем,
    // чтобы конфиг остался валидным — позиционирование аутбаундов больше не используется
    public function stripPlaceholders(array $c, string $mode): array
    {
        $json = json_encode($c);
        if ($json === false || (!str_contains($json, '~hop~') && !str_contains($json, '~ext~'))) {
            return $c;
        }
        $key  = $mode == 'cl' ? 'proxies' : 'outbounds';
        $name = $mode == 'cl' ? 'name' : 'tag';
        $tags = ['~hop~', '~ext~'];
        foreach ($c[$key] ?? [] as $k => $v) {
            if (in_array($v[$name] ?? '', $tags, true)) {
                unset($c[$key][$k]);
                continue;
            }
            if (in_array($v['streamSettings']['sockopt']['dialerProxy'] ?? '', $tags, true)) {
                unset($c[$key][$k]['streamSettings']['sockopt']['dialerProxy']);
                if (empty($c[$key][$k]['streamSettings']['sockopt'])) {
                    unset($c[$key][$k]['streamSettings']['sockopt']);
                }
            }
            if (in_array($v['detour'] ?? '', $tags, true)) {
                unset($c[$key][$k]['detour']);
            }
            if (in_array($v['dialer-proxy'] ?? '', $tags, true)) {
                unset($c[$key][$k]['dialer-proxy']);
            }
        }
        if (!empty($c[$key])) {
            $c[$key] = array_values($c[$key]);
        }
        foreach ($c['proxy-groups'] ?? [] as $k => $g) {
            if (!empty($g['proxies'])) {
                $proxies                          = array_values(array_diff($g['proxies'], $tags));
                $c['proxy-groups'][$k]['proxies'] = $proxies ?: ['DIRECT'];
            }
        }
        foreach (['route', 'routing'] as $section) {
            foreach ($c[$section]['rules'] ?? [] as $k => $r) {
                if (
                    in_array($r['outbound'] ?? '', $tags, true)
                    || in_array($r['outboundTag'] ?? '', $tags, true)
                    || in_array($r['balancerTag'] ?? '', $tags, true)
                ) {
                    unset($c[$section]['rules'][$k]);
                }
            }
            if (!empty($c[$section]['rules'])) {
                $c[$section]['rules'] = array_values($c[$section]['rules']);
            }
        }
        foreach ($c['routing']['balancers'] ?? [] as $k => $b) {
            if (!empty($b['selector'])) {
                $selector                                  = array_values(array_diff($b['selector'], $tags));
                $c['routing']['balancers'][$k]['selector'] = $selector ?: ['direct'];
            }
        }
        return json_decode(str_replace($tags, $mode == 'cl' ? 'DIRECT' : 'direct', json_encode($c)), true);
    }

    public function subscription($return = false)
    {
        switch ($_GET['t']) {
            case 's':
                $type = 'v2ray';
                break;
            case 'si':
                $type = 'sing';
                break;
            case 'cl':
                $type = 'clash';
                break;
        }
        $pac    = $this->getPacConf();
        $domain = $_GET['cdn'] ?: ($_SERVER['SERVER_NAME'] ?: $this->getDomain($pac['transport'] != 'Reality'));
        $xr     = $this->getXray();
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash   = $this->getHashBot();

        $flag = true;
        $client = null;
        foreach ($xr['inbounds'][0]['settings']['clients'] as $k => $v) {
            if ($v['id'] == $_GET['s']) {
                if (empty($v['off'])) {
                    $flag = false;
                }
                $template = base64_decode($v["{$type}template"]);
                $uid      = $v['id'];
                $email    = $v['email'];
                $client   = $v;
                break;
            }
        }
        if ($flag) {
            header('500', true, 500);
            exit;
        }

        if (!$return && !$this->processHwidRequest($client)) {
            exit;
        }

        if (!empty($_GET['r'])) {
            $si = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
                'h' => $hash,
                't' => 'si',
                's' => $uid,
            ]));
            $v2 = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
                'h' => $hash,
                't' => 's',
                's' => $uid,
            ]));
            $cl = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
                'h' => $hash,
                't' => 'cl',
                's' => $uid,
            ]));
            switch ($_GET['r']) {
                case 'si':
                    header("Location: sing-box://import-remote-profile/?url=$si");
                    exit;
                case 'st':
                    header("Location: streisand://import/$v2");
                    exit;
                case 'v':
                    header("Location: v2rayng://install-config?url=$v2");
                    exit;
                case 'k':
                    header("Location: karing://install-config?url=$si");
                    exit;
                case 'h':
                    header("Location: hiddify://install-config/?url=$si");
                    exit;
                case 'c':
                    header("Location: clash://install-config/?url=$cl&overwrite=no&name=$email");
                    exit;
                case 'rh':
                    header("Location: rabbithole://add/$cl");
                    exit;
            }
        }
        switch (true) {
            case !empty($template) && $template == 'origin':
            case empty($template) && empty($pac["default{$type}template"]):
            case empty($template) && empty($pac["{$type}templates"][base64_decode($pac["default{$type}template"])]):
            case !empty($template) && empty($pac["{$type}templates"][$template]):
                $c = json_decode(file_get_contents("/config/{$type}.json"), true);
                break;
            case !empty($template):
                $c = $pac["{$type}templates"][$template];
                break;

            default:
                $c = $pac["{$type}templates"][base64_decode($pac["default{$type}template"])];
                break;
        }

        $outbound = $pac['outbound'] ?: 'proxy';
        $c = json_decode($this->replaceTags(json_encode($c), [
            '~outbound~' => $outbound,
        ]), true);
        foreach ($c['outbounds'] as $k => $v) {
            if ($v['tag'] == $outbound) {
                $index = $k;
                break;
            }
        }
        if (!isset($index)) {
            foreach ($c['proxies'] as $k => $v) {
                if ($v['name'] == $outbound) {
                    $index = $k;
                    break;
                }
            }
        }

        switch ($_GET['t']) {
            case 's':
                $c['outbounds'][$index]['settings']['vnext'][0]['address']  = '~domain~';
                $c['outbounds'][$index]['settings']['vnext'][0]['users'][0] = [
                    'id'         => '~uid~',
                    'encryption' => 'none',
                ];
                // отпечаток из настроек vless; пусто = не трогаем конфиг и берём то,
                // что было в шаблоне (поведение до появления настройки)
                $fingerprint = $this->fingerprint('v2ray', $pac);
                if ($fingerprint === '') {
                    $fingerprint = (string) ($c['outbounds'][$index]['streamSettings']['realitySettings']['fingerprint']
                        ?? $c['outbounds'][$index]['streamSettings']['tlsSettings']['fingerprint']
                        ?? '');
                }
                switch ($pac['transport']) {
                    case 'Reality':
                        $c['outbounds'][$index]['settings']['vnext'][0]['users'][0]["flow"] = "xtls-rprx-vision";
                        $realitySettings = [
                            "serverName" => '~server_name~',
                            "publicKey"  => '~public_key~',
                            "shortId"    => '~short_id~',
                        ];
                        if ($fingerprint !== '') {
                            $realitySettings['fingerprint'] = $fingerprint;
                        }
                        $c['outbounds'][$index]['streamSettings'] = [
                            "network"         => "tcp",
                            "security"        => "reality",
                            "realitySettings" => $realitySettings,
                        ];
                        $c['outbounds'][$index]['mux'] = [
                            "enabled"     => false,
                            "concurrency" => -1
                        ];
                        break;
                    case 'xhttp':
                        $c['outbounds'][$index]['streamSettings'] = [
                            "network"  => "xhttp",
                            "security" => "tls",

                            "xhttpSettings" => [
                                "host" => "~domain~",
                                "mode" => "packet-up",
                                "path" => "/ws$hash",

                                "extra" => [
                                    "scMaxEachPostBytes"    => 1000000,
                                    "scMinPostsIntervalMs"  => 30,
                                    "scStreamUpServerSecs"  => "20-80",
                                    "xmux" => [
                                        "cMaxReuseTimes"    => 0,
                                        "hKeepAlivePeriod"  => 0,
                                        "hMaxRequestTimes"  => "600-900",
                                        "hMaxReusableSecs"  => "1800-3000",
                                        "maxConcurrency"    => "16-32",
                                        "maxConnections"    => 0,
                                    ],
                                    "xPaddingBytes" => "100-1000",
                                    "noGRPCHeader"  => false
                                ]
                            ],

                            "tlsSettings" => array_merge([
                                "allowInsecure" => false,
                                "alpn"          => ["h2", "http/1.1"],
                                "serverName"    => "~domain~",
                                "show"          => false
                            ], $fingerprint !== '' ? ["fingerprint" => $fingerprint] : [])
                        ];
                        unset($c['outbounds'][$index]['mux']);
                        break;

                    default:
                        $c['outbounds'][$index]['streamSettings'] = [
                            "network"    => "ws",
                            "security"   => "tls",
                            "wsSettings" => [
                                "path" => "/ws$hash?ed=2560"
                            ],
                            "tlsSettings" => array_merge([
                                "allowInsecure" => false,
                                "serverName"    => '~domain~',
                            ], $fingerprint !== '' ? ["fingerprint" => $fingerprint] : [])
                        ];
                        unset($c['outbounds'][$index]['mux']);
                        break;
                }

                break;
            case 'si':
                $c['outbounds'][$index]['uuid'] = '~uid~';
                // sing-box: packet_encoding="" отключает XUDP, а под flow=xtls-rprx-vision
                // Xray отклоняет обычную UDP-команду ("xtls-rprx-vision doesn't support UDP").
                // Пустое/неизвестное значение убираем — sing-box включит XUDP по умолчанию
                // (так же, как для внешних узлов); явные xudp/packetaddr не трогаем.
                $packetEncoding = $c['outbounds'][$index]['packet_encoding'] ?? null;
                if ($packetEncoding !== null && !in_array((string) $packetEncoding, ['xudp', 'packetaddr'], true)) {
                    unset($c['outbounds'][$index]['packet_encoding']);
                }
                switch ($pac['transport']) {
                    case 'Reality':
                        unset($c['outbounds'][$index]["transport"]);
                        $c['outbounds'][$index]['flow']                         = 'xtls-rprx-vision';
                        $c['outbounds'][$index]['tls']['reality']['public_key'] = '~public_key~';
                        $c['outbounds'][$index]['tls']['server_name']           = '~server_name~';
                        $c['outbounds'][$index]['tls']['reality']['short_id']   = '~short_id~';
                        break;
                    case 'xhttp':
                        unset($c['outbounds'][$index]['flow']);
                        unset($c['outbounds'][$index]['tls']['reality']);

                        $c['outbounds'][$index]["transport"] = [
                            "type" => "xhttp",
                            "host" => "~domain~",
                            "mode" => "packet-up",
                            "path" => "/ws$hash",  // ← путь WS + hash
                            "xmux" => [
                                // sing-box: max_connections нельзя задавать вместе с max_concurrency
                                // (ядро отказывается грузить конфиг), поэтому ограничиваем только
                                // число потоков на соединение. c_max_reuse_times 0 = без лимита,
                                // как cMaxReuseTimes:0 в xray-шаблоне выше.
                                "max_concurrency"   => "16-32",
                                "c_max_reuse_times" => "0",
                                "h_max_request_times" => "600-900",
                                "h_max_reusable_secs" => "1800-3000",
                                "h_keep_alive_period" => 60
                            ]
                        ];

                        $c['outbounds'][$index]['tls'] = [
                            "enabled"     => true,
                            "insecure"    => false,
                            "server_name" => "~domain~",
                            "alpn"        => ["h2"]
                        ];
                        break;

                    default:
                        unset($c['outbounds'][$index]['tls']['reality']);
                        unset($c['outbounds'][$index]['flow']);
                        $c['outbounds'][$index]["transport"] = [
                            "type" => "ws",
                            "path" => "/ws$hash"
                        ];
                        $c['outbounds'][$index]['tls']['server_name'] = '~domain~';
                        break;
                }
                // отпечаток uTLS из настроек vless (кнопка-цикл sing-box); пусто = не
                // трогаем конфиг: utls остаётся таким, каким пришёл из шаблона
                $fpSing = $this->fingerprint('sing', $pac);
                if ($fpSing !== '' && !empty($c['outbounds'][$index]['tls']['enabled'])) {
                    $c['outbounds'][$index]['tls']['utls'] = [
                        'enabled'     => true,
                        'fingerprint' => $fpSing,
                    ];
                }
                break;
            case 'cl':
                // mihomo удалил global-client-fingerprint (ядро пишет в лог
                // "The `global-client-fingerprint` configuration is removed"):
                // отпечаток задаётся только у прокси; старые шаблоны чистим здесь
                unset($c['global-client-fingerprint']);
                $c['proxies'][$index]['server'] = '~domain~';
                $c['proxies'][$index]['uuid']   = '~uid~';
                // отпечаток uTLS из настроек vless (кнопка-цикл mihomo); пусто = не трогаем
                $fpClash = $this->fingerprint('clash', $pac);
                if ($fpClash !== '') {
                    $c['proxies'][$index]['client-fingerprint'] = $fpClash;
                }
                switch (true) {
                    case $pac['transport'] == 'Reality':
                        unset($c['proxies'][$index]["ws-opts"]);
                        unset($c['proxies'][$index]["skip-cert-verify"]);
                        $c['proxies'][$index]["network"]      = "tcp";
                        $c['proxies'][$index]['flow']         = 'xtls-rprx-vision';
                        $c['proxies'][$index]['servername']  = '~server_name~';
                        $c['proxies'][$index]['reality-opts'] = [
                            'public-key' => '~public_key~',
                            'short-id'   => '~short_id~',
                            // xray >= 26.9.8 требует от клиента ML-KEM keyshare для REALITY;
                            // без флага mihomo/Clash получает "REALITY authentication failed"
                            // (MetaCubeX/mihomo#3573, 3x-ui#6568)
                            'support-x25519mlkem768' => true,
                        ];
                        break;
                    case $pac['transport'] == 'xhttp':
                        unset($c['proxies'][$index]['ws-opts']);
                        unset($c['proxies'][$index]['flow']);
                        unset($c['proxies'][$index]['reality-opts']);

                        $c['proxies'][$index]['network']            = 'xhttp';
                        $c['proxies'][$index]['tls']                = true;
                        $c['proxies'][$index]['alpn']               = ['h2'];
                        $c['proxies'][$index]['servername']         = '~domain~';
                        $c['proxies'][$index]['skip-cert-verify']   = false;

                        $c['proxies'][$index]['xhttp-opts'] = [
                            'host'                   => '~domain~',
                            'path'                   => "/ws$hash",
                            'mode'                   => 'packet-up',
                            'no-grpc-header'         => false,
                            'x-padding-bytes'        => '100-1000',
                            'sc-max-each-post-bytes' => 1000000,
                            'reuse-settings'         => [
                                'max-connections'   => '0',
                                'max-concurrency'   => '8-16',
                                'c-max-reuse-times' => '0',
                                'h-max-request-times' => '100-200',
                                'h-max-reusable-secs' => '1800-3000',
                            ],
                        ];
                        break;

                    default:
                        unset($c['proxies'][$index]['flow']);
                        unset($c['proxies'][$index]['reality-opts']);
                        $c['proxies'][$index]["network"]          = "ws";
                        $c['proxies'][$index]["ws-opts"]['path']  = "/ws$hash";
                        $c['proxies'][$index]["skip-cert-verify"] = false;
                        $c['proxies'][$index]['servername']       = '~domain~';
                        break;
                }


                    if (!empty($client['awg']) && !empty($awg = $this->getAwgClient($client['awg']))) {
                        $c['proxies'][$index + 1] = [
                            "name"        => 'awg',
                            "type"        => 'wireguard',
                            "server"      => $awg['server'],
                            "port"        => $awg['port'],
                            "ip"          => $awg['ip'],
                            "private-key" => $awg['private-key'],
                            "public-key"  => $awg['public-key'],
                            "allowed-ips" => [
                                "0.0.0.0/0",
                            ],
                            "mtu"                  => $awg['mtu'],
                            "persistent-keepalive" => 20,
                            "udp"                  => true,
                        ];
                        if (!empty($awg['pre-shared-key'])) {
                            $c['proxies'][$index + 1]['pre-shared-key'] = $awg['pre-shared-key'];
                        }
                        if (!empty($awg['amnezia-wg-option'])) {
                            $c['proxies'][$index + 1]['amnezia-wg-option'] = $awg['amnezia-wg-option'];
                        }
                        $c['proxy-groups'][0]['proxies'][] = 'awg';
                    }

                $tunpackage = array_filter($pac['tunpackage'] ?? []);
                $tunprocess = array_filter($pac['tunprocess'] ?? []);
                if (!empty($tunpackage) || !empty($tunprocess)) {
                    if (!empty($tunpackage)) {
                        if (!empty($pac['tunpackagemode'])) {
                            $c['tun']['exclude-package'] = array_keys($tunpackage);
                        } else {
                            $c['tun']['include-package'] = array_keys($tunpackage);
                        }
                    }
                    if (!empty($tunprocess)) {
                        if (!empty($pac['tunprocessmode'])) {
                            $c['tun']['exclude-process'] = array_keys($tunprocess);
                        } else {
                            $c['tun']['include-process'] = array_keys($tunprocess);
                        }
                    }
                }
                break;
        }
        // профиль внешнего аутбаунда (?e=N, с 1): основной outbound подменяется выбранным узлом —
        // так можно переключаться между узлами и в xray-клиентах, где селектора нет.
        // у пользователя со сгенерированным warp-профилем он главнее: ?e= игнорируем
        $profiles = $this->extProfiles($pac);
        $e        = (int) ($_GET['e'] ?? 0);
        if ($e > 0 && empty($client['warp']) && !empty($profiles[$e - 1]) && $index !== null) {
            $key  = $_GET['t'] == 'cl' ? 'proxies' : 'outbounds';
            $name = $_GET['t'] == 'cl' ? 'name' : 'tag';
            $node = $this->parseNode($profiles[$e - 1]);
            if (!empty($node) && !empty($built = $this->hopOutbound($node, $type, (string) ($c[$key][$index][$name] ?? $outbound)))) {
                if ($_GET['t'] == 'si' && ($node['proto'] ?? 'vless') !== 'vless') {
                    // в новых sing-box wireguard — endpoint: убираем vless из outbounds,
                    // тег переиспользуем в endpoints (правила на него по-прежнему ссылаются)
                    $c['endpoints'][] = $built;
                    unset($c[$key][$index]);
                    $c[$key] = array_values($c[$key]);
                    $index   = null; // основной outbound больше не нужен — и диалер к нему не вешаем
                } else {
                    $c[$key][$index] = $built;
                }
            }
            // в профиле свои внешние аутбаунды не нужны
            $pac['externaloutbounds'] = [];
        }
        // warp-профиль пользователя: в его клиентских конфигах основной outbound заменяется на
        // собственный WARP (профиль лежит в самом клиенте xray.json). Тег/имя основного outbound'а
        // сохраняем — правила, группы и балансеры продолжают ссылаться на него
        if (!empty($client['warp']) && isset($index) && !empty($warpNode = $this->parseNode((string) $client['warp']))) {
            $key   = $_GET['t'] == 'cl' ? 'proxies' : 'outbounds';
            $name  = $_GET['t'] == 'cl' ? 'name' : 'tag';
            $wt    = (string) ($c[$key][$index][$name] ?? $outbound);
            $built = $this->hopOutbound($warpNode, $type, $wt);
            if (empty($built) && !empty($warpNode['amnezia'])) {
                // amnezia-параметры (Jc/S1/H1-4/I1) понимает только mihomo: xray и sing-box
                // получают чистый wireguard — заголовки WG у Cloudflare и так стандартные
                $plain            = $warpNode;
                $plain['proto']   = 'wireguard';
                $plain['amnezia'] = [];
                $built            = $this->hopOutbound($plain, $type, $wt);
            }
            if (!empty($built)) {
                if ($_GET['t'] == 'si') {
                    // в sing-box wireguard живёт в endpoints: тег переиспользуем, vless убираем
                    $c['endpoints'][] = $built;
                    unset($c[$key][$index]);
                    $c[$key] = array_values($c[$key]);
                    $index   = null;
                } else {
                    $c[$key][$index] = $built;
                    // цепочку (dialer) на wireguard не вешаем: UDP-туннель через прокси не провести
                    if (!empty($pac['hop'])) {
                        $index = null;
                    }
                }
            }
        }
        $c = $this->applyOutbounds($c, $index ?? null, $pac, $type, $_GET['t']);
        // элементы списков, которым назначен внешний узел (маршруты по спискам)
        $targets = $this->listTargets($pac);
        $c = json_decode($this->replaceTags(json_encode($c), [
            '"~pac~"'        => json_encode(array_keys(array_filter($pac['includelist'] ?: []))),
            '"~block~"'      => json_encode(array_keys(array_filter($pac['blocklist'] ?: []))),
            '"~warp~"'       => json_encode(array_keys(array_filter($pac['warplist'] ?: []))),
            '"~process~"'    => json_encode(array_keys(array_filter($pac['processlist'] ?: []))),
            '"~package~"'    => json_encode(array_keys(array_filter($pac['packagelist'] ?: []))),
            '"~subnet~"'     => json_encode(array_keys(array_filter($pac['subnetlist'] ?: []))),
            '~dns~'          => "https://$domain/dns-query$hash/$uid",
            '~dnspath~'      => "/dns-query$hash/$uid",
            '~uid~'          => $uid,
            '~domain~'       => $domain,
            '~directdomain~' => $pac['domain'] ?? '',
            '~cdndomain~'    => $pac['linkdomain'] ?? '',
            '~short_id~'     => $xr['inbounds'][0]['streamSettings']['realitySettings']['shortIds'][0],
            '~email~'        => $email,
            '~public_key~'   => $pac['xray'] ?? '',
            '~server_name~'  => $xr['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0],
            '~ip~'           => $this->ip,
            '~outbound~'     => $outbound,
        ]), true);

        // hosts из настроек: дописываем в клиентский конфиг
        $hosts = array_filter((array) ($pac['hosts'] ?? []), fn($ip) => $ip !== '');
        if (!empty($hosts)) {
            switch ($_GET['t']) {
                case 's':
                    // xray: свои hosts в dns (servers по умолчанию localhost, поведение резолва не меняется)
                    $c['dns']['hosts'] = array_merge((array) ($c['dns']['hosts'] ?? []), $hosts);
                    break;
                case 'si':
                    // sing-box: hosts-сервер + правило, иначе он не выберется.
                    // без dns-секции в шаблоне не добавляем, чтобы не сломать резолв
                    if (!empty($c['dns']['servers'])) {
                        $c['dns']['servers'][] = [
                            'type'       => 'hosts',
                            'tag'        => 'hosts',
                            'predefined' => $hosts,
                        ];
                        $c['dns']['rules'] = array_merge([[
                            'domain' => array_keys($hosts),
                            'action' => 'route',
                            'server' => 'hosts',
                        ]], (array) ($c['dns']['rules'] ?? []));
                    }
                    break;
                case 'cl':
                    $c['hosts'] = array_merge((array) ($c['hosts'] ?? []), $hosts);
                    break;
            }
        }

        switch ($_GET['t']) {
            case 's':
                $c = $this->splitXrayTargets($c, $targets);
                if (!empty($c['routing']['rules'])) {
                    $ips = $domains = [];
                    foreach ($c['routing']['rules'] as $k => $v) {
                        if (array_key_exists('domain', $v) && !empty($v['domain'])) {
                            foreach ($v['domain'] as $j) {
                                if (!preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', $j)) {
                                    $domains[$v['outboundTag']][] = $j;
                                } else {
                                    $ips[$v['outboundTag']][] = $j;
                                }
                            }
                        }
                        if (array_key_exists('ip', $v) && !empty($v['ip'])) {
                            foreach ($v['ip'] as $j) {
                                if (!preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', $j)) {
                                    $domains[$v['outboundTag']][] = $j;
                                } else {
                                    $ips[$v['outboundTag']][] = $j;
                                }
                            }
                        }
                    }
                    $c['routing']['rules'] = [];

                    if (!empty($domains)) {
                        foreach ($domains as $k => $v) {
                            $c['routing']['rules'][] = [
                                "type"        => "field",
                                "outboundTag" => $k,
                                "domain"      => $v
                            ];
                        }
                    }
                    if (!empty($ips)) {
                        foreach ($ips as $k => $v) {
                            $c['routing']['rules'][] = [
                                "type"        => "field",
                                "outboundTag" => $k,
                                "ip"          => $v
                            ];
                        }
                    }
                }
                break;
            case 'si':
                $c['route'] = $this->splitSingTargets($c['route'], $targets);
                $c['route'] = $this->addRuleSet($c['route']);
                $c['route'] = $this->createRuleSet($c['route'], $uid, $domain);
                // sing-box 1.14: download_detour в remote rule-set устарел (в 1.16 удалят),
                // вместо него — top-level http_clients: клиент direct с detour direct.
                // rule-set'ы ссылаются на него по тегу (http_client: direct)
                if (!empty($c['route']['rule_set'])) {
                    $clients = (array) ($c['http_clients'] ?? []);
                    if (!in_array('direct', array_column($clients, 'tag'), true)) {
                        $clients[] = ['tag' => 'direct', 'detour' => 'direct'];
                    }
                    $c['http_clients'] = $clients;
                }
                if (!empty($c['route']['rules'])) {
                    foreach ($c['route']['rules'] as $k => $v) {
                        if (count($v) == 1 && array_key_exists('outbound', $v)) {
                            unset($c['route']['rules'][$k]);
                        }
                    }
                    $c['route']['rules'] = array_values($c['route']['rules']);
                }
                if (empty($c['route'])) {
                    unset($c['route']);
                }
                break;
            case 'cl':
                $c = $this->splitClashTargets($c, $targets);
                $c = $this->addClashRuleSet($c);
                if (!empty($c['rules'])) {
                    $c = $this->clashRules($c, $uid, $domain);
                    if (count($c['rules']) == 1) {
                        unset($c['rules']);
                    }
                }
                break;
        }
        // sing-box: правила переключаем на селектор только после сборки rule-set'ов
        $c = $this->extRoutes($c);

        if (!empty($return)) {
            if ($_GET['t'] == 'cl') {
                return yaml_emit($c);
            }
            return json_encode($c);
        }

        if ($_GET['t'] == 'cl') {
            header('Content-type: text/yaml');
            echo yaml_emit($c);
            return;
        }

        header('Content-type: application/json');
        echo json_encode($c);
    }

    public function getAwgClient($pk)
    {
        $c   = $this->getPacConf();
        $wg  = json_decode(file_get_contents($this->clients), true) ?: [];
        $wg1 = json_decode(file_get_contents($this->clients1), true) ?: [];
        foreach ($wg as $k => $v) {
            if ($v['interface']['PrivateKey'] == $pk) {
                $container = '';
                $cl = $v;
                break;
            }
        }
        foreach ($wg1 as $k => $v) {
            if ($v['interface']['PrivateKey'] == $pk) {
                $container = 'wg1_';
                $cl = $v;
                break;
            }
        }

        if (empty($cl)) {
            return false;
        }

        return [
            "amnezia-wg-option" => $this->amneziaCompatKeys($container),
            "pre-shared-key"    => $c["{$container}presharedkey"],
            "server"            => explode(':', $cl['peers'][0]['Endpoint'])[0],
            "port"              => explode(':', $cl['peers'][0]['Endpoint'])[1],
            "ip"                => explode('/', $cl['interface']['Address'])[0],
            "private-key"       => $cl['interface']['PrivateKey'],
            "public-key"        => $cl['peers'][0]['PublicKey'],
            "mtu"               => $c["{$container}mtu"] ?? $this->mtu,
        ];
    }

    // интервал обновления rule-set'ов, которые бот собирает сам из списков
    // (sing-box createruleset и mihomo-правила со списком): vless -> ruleset interval.
    // Хранится в pac.json (`ruleset_interval`, секунды), по умолчанию 60.
    public function rulesetIntervalSeconds(?array $pac = null): int
    {
        $pac = $pac ?? $this->getPacConf();
        $sec = (int) ($pac['ruleset_interval'] ?? 0);
        return $sec > 0 ? $sec : 60;
    }

    // то же в виде duration для sing-box (update_interval): 60s, 30m, 12h, 1d
    public function rulesetIntervalTime(?array $pac = null): string
    {
        $sec = $this->rulesetIntervalSeconds($pac);
        foreach (['d' => 86400, 'h' => 3600, 'm' => 60] as $unit => $size) {
            if ($sec % $size === 0) {
                return ($sec / $size) . $unit;
            }
        }
        return $sec . 's';
    }

    // диалог настройки: спрашиваем интервал обновления рулсетов (60, 60s, 30m, 12h, 1d)
    public function rulesetIntervalAsk()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} " . $this->i18n('ruleset interval prompt'),
            $this->input['message_id'],
            reply: $this->i18n('ruleset interval prompt'),
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setRulesetInterval',
            'args'          => [],
        ];
    }

    public function setRulesetInterval($text)
    {
        $text = trim((string) $text);
        if (!preg_match('~^(\d+)([smhd]?)$~i', $text, $t)) {
            $this->send($this->input['chat'], $this->i18n('wrong format'), $this->input['message_id']);
            sleep(2);
            $this->xray();
            return;
        }
        $unit = strtolower($t[2] ?: 's');
        $sec  = (int) $t[1] * ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][$unit];
        if ($sec < 1) {
            $this->send($this->input['chat'], $this->i18n('wrong format'), $this->input['message_id']);
            sleep(2);
            $this->xray();
            return;
        }
        // больше 30 дней держать смысла нет
        $this->patchPacConf(['ruleset_interval' => min($sec, 2592000)]);
        $this->xray();
    }

    // ключ rulessetlist: outbound[:behavior]:time:URL (behavior нужен mihomo, по умолчанию domain).
    // time — секунды голой цифрой (60) или с единицей: 60s, 30m, 12h, 1d.
    // 'time' — нормализованная строка длительности для sing-box (update_interval),
    // 'seconds' — то же в секундах для mihomo (interval).
    public function parseRuleSetKey(string $key): array
    {
        if (!preg_match('~^([^:]+):(?:([^:]+):)?(\d+[smhd]?):(https?://.+)$~i', $key, $m)) {
            return [];
        }
        if (!preg_match('~^(\d+)([smhd]?)$~i', $m[3], $t)) {
            return [];
        }
        $num  = (int) $t[1];
        $unit = strtolower($t[2] ?: 's');
        return [
            'type'     => $m[1],
            'behavior' => $m[2] !== '' ? $m[2] : 'domain',
            'time'     => $num . $unit,
            'seconds'  => $num * ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][$unit],
            'url'      => $m[4],
        ];
    }

    // цель в rules: служебные (direct/reject/block/proxy) — капсом, свой аутбаунд — как назван
    public function ruleSetTarget(string $type): string
    {
        switch (strtolower($type)) {
            case 'block':
            case 'reject':
            case 'reject-drop':
                return 'REJECT';
            case 'direct':
                return 'DIRECT';
            case 'proxy':
                return 'PROXY';
        }
        return $type;
    }

    public function addClashRuleSet($c)
    {
        $p = $this->getPacConf();
        if (!empty($p['rulessetlist']) && $c['add-rule-providers']) {
            foreach ($p['rulessetlist'] as $k => $v) {
                if (empty($v)) {
                    continue;
                }
                $set = $this->parseRuleSetKey((string) $k);
                if (empty($set) || !preg_match('~\.(mrs|yaml|yml)$~', $set['url'], $m)) {
                    continue;
                }
                $url    = $set['url'];
                $target = $this->ruleSetTarget($set['type']);
                $c['rule-providers'][$url] = [
                    'type'     => 'http',
                    'url'      => $url,
                    'interval' => $set['seconds'],
                    'behavior' => $set['behavior'],
                    'format'   => $m[1],
                ];
                if ($target === 'REJECT') {
                    // блокирующие наборы ставим первыми
                    array_unshift($c['rules'], ['RULE-SET', $url, $target]);
                } else {
                    // остальные — перед MATCH
                    array_splice($c['rules'], count($c['rules']) - 1, 0, [['RULE-SET', $url, $target]]);
                }
            }
        }
        unset($c['add-rule-providers']);
        if (empty($c['rule-providers'])) {
            unset($c['rule-providers']);
        }
        return $c;
    }

    public function clashRules($c, $uid, $domain)
    {
        $scheme   = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash     = $this->getHashBot();
        $interval = $this->rulesetIntervalSeconds();
        foreach ($c['rules'] as $v) {
            if (array_key_exists('list', $v)) {
                if ($v['type'] == 'RULE-SET') {
                    if (!empty($_GET['r']) && $v['name'] == $_GET['r']) {
                        header("Content-Disposition: attachment; filename={$v['name']}.yaml");
                        header('Content-Type: text/yaml');
                        switch ($v['name']) {
                            case 'process':
                            case 'package':
                                echo yaml_emit(['payload' => array_map(fn($e) => "PROCESS-NAME,$e", $v['list'])]);
                                break;

                            default:
                                echo yaml_emit(['payload' => array_map(function($e) {
                                    if (preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', $e, $m)) {
                                        return "IP-CIDR,$e" . (empty($m[1]) ? '/32' : '');
                                    } else {
                                        return "DOMAIN-SUFFIX,$e";
                                    }
                                }, $v['list'])]);
                                break;

                        }
                        exit;
                    }
                    $c['rule-providers'][$v['name']] = [
                        'type'     => 'http',
                        'url'      => "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
                            'h' => $hash,
                            't' => 'cl',
                            's' => $uid,
                            'r' => $v['name'],
                        ])),
                        // интервал обновления задаётся настройкой vless -> ruleset interval
                        'interval' => $interval,
                        'behavior' => $v['behavior'],
                        'format'   => 'yaml',
                    ];
                    $tmp[] = "{$v['type']}, {$v['name']}, {$v['action']}";
                } else {
                    if (!empty($v['list'])) {
                        foreach ($v['list'] as $j) {
                            $tmp[] = "{$v['type']}, $j, {$v['action']}";
                        }
                    }
                }
            } else {
                $tmp[] = implode(', ', $v);
            }
        }
        $c['rules'] = $tmp;
        return $c;
    }

    public function replaceTags($subject, $tags)
    {
        return str_replace(array_keys($tags), array_values($tags), $subject);
    }

    public function addRuleSet($route)
    {
        if (!empty($route['rules'])) {
            foreach ($route['rules'] as $k => $v) {
                if (!empty($v['addruleset'])) {
                    $t[$v['outbound'] ?: 'block'] = $k;
                }
            }
            $p = $this->getPacConf();
            if (!empty($p['rulessetlist'])) {
                foreach ($p['rulessetlist'] as $k => $v) {
                    if (empty($v)) {
                        continue;
                    }
                    $set = $this->parseRuleSetKey((string) $k);
                    if (empty($set) || !preg_match('~\.srs$~', $set['url']) || empty($route['rules'][$t[$set['type']]])) {
                        continue;
                    }
                    $route['rule_set'][] = [
                        "tag"             => $k,
                        "type"            => "remote",
                        "format"          => "binary",
                        "url"             => $set['url'],
                        // sing-box 1.14+: download_detour устарел (удаление в 1.16),
                        // качаем списки через HTTP-клиент direct из top-level http_clients
                        "http_client"     => "direct",
                        "update_interval" => $set['time'],
                    ];
                    $route['rules'][$t[$set['type']]]['rule_set'][] = $k;
                }
            }
            foreach ($route['rules'] as $k => $v) {
                unset($route['rules'][$k]['addruleset']);
            }
        }
        return $route;
    }

    public function cleanEmptyKeys(array $arr)
    {
        foreach ($arr as $k => $v) {
            if (empty($v)) {
                unset($arr[$k]);
            } elseif (is_array($v)) {
                $arr[$k] = $this->cleanEmptyKeys($v);
                if (empty($arr[$k])) {
                    unset($arr[$k]);
                }
            }
        }
        return $arr;
    }

    public function createSrs(string $name, array $rules)
    {
        $rules = $this->cleanEmptyKeys($rules);
        header("Content-Disposition: attachment; filename=$name.srs");
        header('Content-Type: application/binary');
        $f = "/tmp/$name" . time() . rand(1, 100);
        foreach ($rules as $k => $v) {
            if (array_key_exists('domain_suffix', $v)) {
                foreach ($v['domain_suffix'] as $j) {
                    if (!preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', $j, $m)) {
                        $domains[] = $j;
                    } else {
                        $ips[] = $j . (empty($m[1]) ? '/32' : '');
                    }
                }
                unset($rules[$k]['domain_suffix']);
                if (!empty($domains)) {
                    $rules[$k]['domain_suffix'] = $domains;
                }
                if (!empty($ips)) {
                    $rules[$k]['ip_cidr'] = $ips;
                }
            }
        }
        file_put_contents($f, json_encode([
            'version' => 1,
            'rules'   => $rules ?: [],
        ]));
        exec("sing-box rule-set compile $f");
        echo file_get_contents("$f.srs");
        unlink($f);
        unlink("$f.srs");
        exit;
    }

    public function createRuleSet($route, $uid, $domain)
    {
        $scheme   = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash     = $this->getHashBot();
        $interval = $this->rulesetIntervalTime();

        foreach ($route['rules'] as $k => $v) {
            if (!empty($v['createruleset'])) {
                foreach ($v['createruleset'] as $r) {
                    if (!empty($_GET['r']) && $r['name'] == $_GET['r']) {
                        $this->createSrs($r['name'], $r['rules']);
                    }
                    $ruleset[] = [
                        "tag"             => $r['name'],
                        "url"             => "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
                            'h' => $hash,
                            't' => 'si',
                            's' => $uid,
                            'r' => $r['name'],
                        ])),
                        // интервал обновления задаётся настройкой vless -> ruleset interval
                        "update_interval" => $interval,
                        "type"            => "remote",
                        "format"          => "binary",
                        // sing-box 1.14+: download_detour устарел (удаление в 1.16),
                        // качаем списки через HTTP-клиент direct из top-level http_clients
                        "http_client"     => "direct",
                    ];
                    $route['rules'][$k]['rule_set'][] = $r['name'];
                }
                unset($route['rules'][$k]['createruleset']);
                if (empty($route['rules'][$k]['rule_set'])) {
                    unset($route['rules'][$k]);
                }
            }
        }
        if (!empty($route['rules'])) {
            $route['rules']    = array_values($route['rules']);
        }
        $route['rule_set'] = array_merge($route['rule_set'] ?: [], $ruleset ?: []);
        if (empty($route['rule_set'])) {
            unset($route['rule_set']);
        }
        return $route;
    }

    public function getXray()
    {
        return json_decode(file_get_contents('/config/xray.json'), true);
    }

    public function setUpstreamDomain($domain)
    {
        $nginx = file_get_contents('/config/upstream.conf');
        $t = preg_replace('~#domain.+#domain~s', "#domain\n$domain reality;\n#domain", $nginx);
        file_put_contents('/config/upstream.conf', $t);
        $this->dockerExec("nginx -s reload 2>&1", 'up');
    }

    public function setUpstreamDomainOcserv($domain)
    {
        $sub   = $this->getHashSubdomain('oc');
        $nginx = file_get_contents('/config/upstream.conf');
        $t     = preg_replace('~#ocserv.+#ocserv~s', $domain ? "#ocserv\n" . ($sub ? '' : '#' ) . "$sub.$domain ocserv;\n#ocserv" : "#ocserv\n#$sub.\$domain ocserv;\n#ocserv", $nginx);
        file_put_contents('/config/upstream.conf', $t);
        $this->dockerExec("nginx -s reload 2>&1", 'up');
    }

    public function setUpstreamDomainNaive($domain)
    {
        $sub   = $this->getHashSubdomain('np');
        $nginx = file_get_contents('/config/upstream.conf');
        $t = preg_replace('~#naive.+#naive~s', $domain ? "#naive\n" . ($sub ? '' : '#' ) . "$sub.$domain naive;\n#naive" : "#naive\n#$sub.\$domain naive;\n#naive", $nginx);
        file_put_contents('/config/upstream.conf', $t);
        $this->dockerExec("nginx -s reload 2>&1", 'up');
    }

    public function getHashBot($notset = false)
    {
        $p = $this->getPacConf();
        if (!empty($p['hashbot'])) {
            return $p['hashbot'];
        }
        $p['hashbot'] = substr(hash('sha256', $this->key), 0, 8);
        if (empty($notset)) {
            $this->setPacConf($p);
        }
        return $p['hashbot'];
    }

    public function cloakNginx()
    {
        $conf     = $this->getPacConf();
        $template = file_get_contents('/config/nginx_default.conf');
        // $template = preg_replace('~server_name ip~', "server_name {$this->ip}", $template);
        $template = preg_replace('~server_name domain~', "server_name " . ($conf['domain'] ? " *.{$conf['domain']} {$conf['domain']}" : '_'), $template);
        if ($conf['domain'] && $conf['letsencrypt']) {
            $template = preg_replace('/#~([^\n]+)?/', "#~{$conf['letsencrypt']}", $template);
            preg_match_all('~#-domain.+?#-domain~s', $template, $m);
            foreach ($m[0] as $v) {
                // именно preg_replace_callback: внутри блока есть nginx-переменные вида $1
                // (rewrite ^(/tgweb[^/]*)$ $1/ last; и т.п.), а в строке замены preg_replace
                // съедает $1 как несуществующую backreference: в domain-вхосте rewrite
                // превращался в "rewrite ... / break;" — любой путь внутри location уходил на "/"
                $template = preg_replace_callback('~#-domain.+?#-domain~s', fn() => $this->uncomment($v, 'domain'), $template, 1);
            }
        }
        $h = $this->getHashBot();
        $s = empty($conf['adgbrowser']) ? '' : '#';
        $r = <<<CONF
        location /adguard/ {
                if (\$cookie_c != "$h") {
                    $s rewrite .* /webapp redirect;
                }
                proxy_pass http://ad/;
                proxy_redirect / /adguard/;
                proxy_cookie_path / /adguard/;
            }
            location
        CONF;
        $template = preg_replace('~(location /adguard.+?})\s*location~s', $r, $template);
        // кука доступа к логам (как у adguard): значение — тот же хеш бота. Куку c=<хеш>
        // выдаёт /webapp<hash>/check/logs после проверки подписи initData телеграма,
        // поэтому /logs в обычном браузере недоступен (редирект на лончер -> корень сайта)
        $template = str_replace('__LOGS_COOKIE__', $h, $template);
        // пути разделов получают хеш бота: /webapp<hash>, /logs<hash> и т.д.
        $template = preg_replace('~(/webapp|/pac|/adguard|/ws|/v2ray|/tgweb|/logs|location /dns-query|location /tg(?=[/\s]))~', '${1}' . $h, $template);
        // кривой конфиг не должен оставлять nginx лежать: тестируем перед reload и откатываемся.
        // если ng не запущен, docker exec не выполнится (code === null) — откат НЕ делаем,
        // иначе только что сгенерированный конфиг затирался бы старым
        $old = @file_get_contents('/config/nginx.conf');
        file_put_contents('/config/nginx.conf', $template);
        $test = $this->dockerExec('nginx -t 2>&1', 'ng');
        if ($test['code'] !== null && strpos($test['out'] . $test['err'], '[emerg]') !== false) {
            if ($old !== false) {
                file_put_contents('/config/nginx.conf', $old);
            }
            $this->dockerExecError('ng', 'nginx -t', trim($test['out'] . $test['err']));
            return $test['out'] . $test['err'];
        }
        $x = $this->getXray();
        if (!empty($x['inbounds'][0]['streamSettings']['wsSettings']['path'])) {
            $x['inbounds'][0]['streamSettings']['wsSettings']['path'] = "/ws$h";
            $this->restartXray($x);
        }
        if (!empty($x['inbounds'][0]['streamSettings']['xhttpSettings']['path'])) {
            $x['inbounds'][0]['streamSettings']['xhttpSettings']['path'] = "/ws$h";
            $this->restartXray($x);
        }

        return $this->dockerExecOut('nginx -s reload', 'ng');
    }

    public function getHashSubdomain($subdomain)
    {
        $p = $this->getPacConf();
        if (isset($p["{$subdomain}_domain"])) {
            return $p["{$subdomain}_domain"];
        }
        $p["{$subdomain}_domain"] = substr(hash('sha256', "$subdomain{$this->key}"), 0, 8);
        $this->setPacConf($p);
        return $p["{$subdomain}_domain"];
    }

    public function addWg($page)
    {
        $text = "Menu -> {$this->getTitleWG()} -> Add peer\n\n";
        $data[] = [
            [
                'text'          =>  $this->i18n('all traffic'),
                'callback_data' => "/add",
            ]
        ];
        $data[] = [
            [
                'text'          =>  $this->i18n('subnet'),
                'callback_data' => "/add_ips",
            ]
        ];
        if ($this->getPacConf()['subnets']) {
            $data[] = [
                [
                    'text'          =>  $this->i18n('listSubnet') . ' (' . count((array) $this->getPacConf()['subnets']) . ')',
                    'callback_data' => "/addSubnets $page",
                ]
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu wg $page",
            ]
        ];
        return [
            'text' => $text,
            'data' => $data,
        ];
    }

    public function adguardBasicAuth()
    {
        return base64_encode('admin:' . $this->getPacConf()['adpswd']);
    }

    public function adguardChBr()
    {
        $c = $this->getPacConf();
        $c['adgbrowser'] = $c['adgbrowser'] ? 0 : 1;
        $this->setPacConf($c);
        $this->cloakNginx();
        $this->answer($this->input['callback_id'], $this->i18n($c['adgbrowser'] ? 'browser_notify_on' : 'browser_notify_off'), true);
        $this->menu('adguard');
    }

    public function adguardMenu()
    {
        $conf   = $this->getPacConf();
        $ip     = $this->ip;
        $domain = $this->getDomain();
        $hash   = $this->getHashBot();
        $scheme = empty($ssl = $this->nginxGetTypeCert()) ? 'http' : 'https';
        $text   = "$scheme://$domain/adguard$hash\nLogin: admin\nPass: <span class='tg-spoiler'>{$conf['adpswd']}</span>\n\n";
        if ($ssl) {
            $text .= "DNS over HTTPS:\n<code>$ip</code>\n<code>$scheme://$domain/dns-query$hash" . (!empty($conf['adguardkey']) ? "/{$conf['adguardkey']}" : '') . "</code>\n\n";
            $text .= "DNS over TLS:\n<code>tls://" . (!empty($conf['adguardkey'] )? "{$conf['adguardkey']}." : '') . "$domain</code>";
        }
        $status = $this->i18n(exec("JSON=1 timeout 2 dnslookup google.com ad") ? 'on' : 'off');
        $safesearch = yaml_parse_file($this->adguard)['filtering']['safe_search']['enabled'];
        $text .= "\n\nstatus: $status\t\tsafesearch: " . $this->i18n($safesearch ? 'on' : 'off');
        $allowedClients = yaml_parse_file($this->adguard)['dns']['allowed_clients'];
        $text .= $allowedClients ? "\n\nallowed clients: \n - " . implode("\n - ", $allowedClients) : '';

        $data = [
            [
                [
                    'text'          => 'web panel',
                    'web_app' => [
                        "url" => "https://$domain/adguard$hash"
                    ],
                ],
                [
                    'text'          => $this->i18n('third party browser') . ': ' . $this->i18n(!empty($conf['adgbrowser']) ? 'on' : 'off'),
                    'callback_data' => '/adguardChBr'
                ],
            ],
            [
                [
                    'text'          => $this->i18n('change password'),
                    'callback_data' => "/adguardpsswd",
                ],
                [
                    'text'          => 'ClientID' . ($conf['adguardkey'] ? ": {$conf['adguardkey']}" : ''),
                    'callback_data' => "/setAdguardKey",
                ],
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('fill allowed clients'),
                'callback_data' => "/adgFillAllowedClients 0",
            ],
            [
                'text'          => $this->i18n('delete allowed clients'),
                'callback_data' => "/adgFillAllowedClients 1",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('check DNS'),
                'callback_data' => "/checkdns",
            ],
            [
                'text'          => $this->i18n('reset settings'),
                'callback_data' => "/adguardreset",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('add upstream'),
                'callback_data' => "/addupstream",
            ],
        ];
        $upstreams = yaml_parse_file($this->adguard)['dns']['upstream_dns'];
        if (!empty($upstreams)) {
            foreach ($upstreams as $k => $v) {
                $data[] = [
                    [
                        'text'          => $v,
                        'callback_data' => "/menu adguard",
                    ],
                    [
                        'text'          => $this->i18n('delete'),
                        'callback_data' => "/delupstream $k",
                    ],
                ];
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        return [
            'text' => $text,
            'data' => $data,
        ];
    }

    public function adgFillAllowedClients($delete = false)
    {
        $pac = $this->getPacConf();
        $out[] = 'Restart Adguard Home';
        $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
        $this->stopAd();
        $c = yaml_parse_file($this->adguard);
        if (!empty($delete)) {
            unset($c['dns']['allowed_clients']);
        } else {
            $c['dns']['allowed_clients'] = [];
            $c['dns']['allowed_clients'][] = '10.10.0.0/24';
            if (!empty($pac['adguardkey'])) {
                $c['dns']['allowed_clients'][] = $pac['adguardkey'];
            }
            $c['dns']['allowed_clients'][] = getenv('WGADDRESS');
            $c['dns']['allowed_clients'][] = getenv('WG1ADDRESS');
            $c['dns']['allowed_clients'][] = '10.10.2.0/24'; // openconnect
            $c['dns']['allowed_clients'][] = '10.0.2.0/24'; // старый пул openconnect (на время перехода)
            if (!empty($xr = $this->getXray())) {
                foreach ($xr['inbounds'][0]['settings']['clients'] as $v) {
                    $c['dns']['allowed_clients'][] = $v['id'];
                }
            }
        }
        yaml_emit_file($this->adguard, $c);
        $this->startAd();
        $this->menu('adguard');
    }

    public function menuLang()
    {
        $data = [];
        $lang = [];
        foreach ($this->i18n as $k => $v) {
            $lang = array_merge($lang, array_keys($v));
        }
        $lang = array_unique($lang);
        foreach ($lang as $v) {
            if ($v != $this->language) {
                $data[] = [
                    [
                        'text'          => $v,
                        'callback_data' => "/lang $v",
                    ],
                ];
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        return [
            'text' => 'Language',
            'data' => $data,
        ];
    }

    public function expireCert()
    {
        $c = openssl_x509_read(file_get_contents("/certs/cert_public"));
        return openssl_x509_parse($c)["validTo_time_t"] ?: false;
    }

    public function domainsCert()
    {
        $domains = openssl_x509_parse(openssl_x509_read(file_get_contents("/certs/cert_public")))['extensions']["subjectAltName"];
        if (empty($domains)) {
            return false;
        }
        return array_map(fn($e) => trim($e), explode(',', str_replace('DNS:', '', $domains)));
    }

    public function updatebot()
    {
        $b = exec('git -C / rev-parse --abbrev-ref HEAD');
        $track  = trim(@file_get_contents('/update/branch'));
        $data = [
            [
                [
                    'text'          => "$b => $track",
                    'callback_data' => "/branches",
                ],
                [
                    'text'    => $this->i18n('changelog'),
                    'web_app' => ['url' => "https://raw.githubusercontent.com/mercurykd/vpnbot/$b/version"],
                ],
            ],
            [
                [
                    'text'          => $this->i18n('update bot'),
                    'callback_data' => "/applyupdatebot",
                ],
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        exec("git -C / branch -vv", $mm);
        return [
            'text' => '<pre><code class="language-shell">' . htmlentities(implode("\n", $mm)) . '</code></pre>',
            'data' => $data,
        ];
    }

    public function applyupdatebot()
    {
        // снимаем метку «есть обновление»: меню не должно показывать её после апдейта
        $this->patchPacConf(['updversion' => null]);
        $this->pinBackup($this->update);
        $this->sendDraft($this->input['from'], 1, 'update');
        file_put_contents('/update/reload_message', "{$this->input['from']}:" . (int) ($this->input['message_id'] ?? 0));
        file_put_contents('/update/key', $this->key);
        file_put_contents('/update/curl', json_encode([
            'chat_id'    => $this->input['chat'],
            'message_id' => (int) ($this->input['message_id'] ?? 0),
            'text'       => '~t~'
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        file_put_contents('/update/pipe', '1');
        $this->delete($this->input['from'], $this->input['message_id']);
    }

    public function restart()
    {
        $this->sendDraft($this->input['from'], 1, 'restart...');
        file_put_contents('/update/reload_message', "{$this->input['from']}:" . (int) ($this->input['message_id'] ?? 0));
        file_put_contents('/update/key', $this->key);
        file_put_contents('/update/curl', json_encode([
            'chat_id'    => $this->input['chat'],
            'message_id' => (int) ($this->input['message_id'] ?? 0),
            'text'       => '~t~'
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        file_put_contents('/update/pipe', '2');
        $this->delete($this->input['from'], $this->input['message_id']);
    }

    public function configMenu()
    {
        $conf = $this->getPacConf();
        $oc   = $this->getHashSubdomain('oc');
        $np   = $this->getHashSubdomain('np');
        if (!empty($conf['domain'])) {
            $ssl_expiry = $this->expireCert();
            $certs      = $this->domainsCert() ?: [];

            $text[] = "<blockquote>";
            $text[] = "Domains:";
            $text[] = $conf['domain'] . (in_array($conf['domain'], $certs) ? ' (ssl: ' . date('Y-m-d H:i:s', $ssl_expiry) . ')' : '');
            $text[] = 'naive ' . "$np.{$conf['domain']}" . (in_array("$np.{$conf['domain']}", $certs) ? ' (ssl: ' . date('Y-m-d H:i:s', $ssl_expiry) . ')' : '');
            $text[] = 'openconnect ' . "$oc.{$conf['domain']}" . (in_array("$oc.{$conf['domain']}", $certs) ? ' (ssl: ' . date('Y-m-d H:i:s', $ssl_expiry) . ')' : '');
            if (!empty($conf['adguardkey'])) {
                $text[] = "{$conf['adguardkey']}.{$conf['domain']}" . (in_array("{$conf['adguardkey']}.{$conf['domain']}", $certs) ? ' (ssl: ' . date('Y-m-d H:i:s', $ssl_expiry) . ')' : '') . ' adguard DOT';
            }
            $text[] = 'telegram api ' . (empty($this->nginxGetTypeCert()) ? 'http' : 'https') . "://{$conf['domain']}/tg{$this->getHashBot()}";
            $text[] = "</blockquote>";
        } else {
            $text[] = $this->i18n('domain explain');
        }
        // блок метрик (виджет нагрузки) перенесён из главного меню: показывается, только если
        // виджет не отправлен (например, html-виджеты отключены телеграмом)
        if (empty($conf['widget_metrics'])) {
            $metrics = $this->metricsBlock();
            if (!empty($metrics)) {
                $text[] = '';
                $text[] = "<code>$metrics</code>";
            }
            // причина, по которой виджета нет (sendWidget/editMessageWidgetData отказал api)
            if (!empty($conf['widget_metrics_error'])) {
                $err = (string) $conf['widget_metrics_error'];
                // телеграм выключил виджеты у всех: сырой код в меню ничего не объясняет
                $text[] = '<i>widget: ' . htmlspecialchars(
                    strpos($err, 'INPUT_MEDIA_WIDGET_NOT_ALLOWED') !== false
                        ? $this->i18n('widget off') . ' (INPUT_MEDIA_WIDGET_NOT_ALLOWED)'
                        : $err,
                    ENT_QUOTES,
                    'UTF-8'
                ) . '</i>';
            }
        }

        $data = [
            [
                [
                    'text'          => ($conf['domain'] ?? '') ? "{$this->i18n('delete')} {$conf['domain']}" : $this->i18n('install domain'),
                    'callback_data' => ($conf['domain'] ?? '') ? '/deldomain' : '/domain',
                ],
                [
                    'text'          => $this->i18n('nip.io'),
                    'callback_data' => '/addNipdomain',
                ],
            ],
        ];
        if (!empty($conf['domain'])) {
            if ($cert = $this->nginxGetTypeCert()) {
                switch ($cert) {
                    case 'letsencrypt':
                        $data[] = [
                            [
                                'text'          => $this->i18n('renew SSL'),
                                'callback_data' => "/setSSL letsencrypt",
                            ],
                            [
                                'text'          => $this->i18n('delete SSL'),
                                'callback_data' => "/deletessl",
                            ],
                        ];
                        break;
                    case 'self':
                        $data[] = [
                            [
                                'text'          => $this->i18n('delete SSL'),
                                'callback_data' => "/deletessl",
                            ],
                        ];
                        break;
                }
            } else {
                $data[] = [
                    [
                        'text'          => $this->i18n('Letsencrypt SSL'),
                        'callback_data' => "/setSSL letsencrypt",
                    ],
                    [
                        'text'          => $this->i18n('Self SSL'),
                        'callback_data' => "/selfssl",
                    ],
                ];
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('Ports'),
                'callback_data' => "/ports",
            ],
            [
                'text'          => $this->i18n('IP ban'),
                'callback_data' => "/ipMenu",
            ],
        ];
        // логи одной строкой: «логи: <сколько занято>» открывает web app (своя страница
        // app/webapp/loki-viewer.html, nginx отдаёт её по /logs<hash>/ и проксирует /logs<hash>/api/ в Loki),
        // «retention: <дней>d» — экран управления сроком хранения.
        // URL — через лончер /webapp<hash>/?to=logs: он проверяет подпись initData телеграма,
        // ставит куку c=<хеш> и только после этого пускает в /logs (из обычного браузера — нет)
        $logUrl = 'https://' . $this->getDomain() . '/webapp' . $this->getHashBot() . '/?to=logs';
        $size   = $this->lokiVolumeSize();
        $days   = $this->lokiRetentionDays();
        $data[] = [
            [
                'text'    => $this->i18n('logs') . ': ' . (is_null($size) ? 'n/a' : $this->sizeFormat($size)),
                'web_app' => ['url' => $logUrl],
            ],
            [
                'text'          => $this->i18n('logs retention') . ': ' . ($days > 0 ? $days . 'd' : $this->i18n('off')),
                'callback_data' => "/lokiMenu",
            ],
        ];

        $data[] = [
            [
                'text'          => $this->i18n('lang'),
                'callback_data' => "/menu lang",
            ],
            [
                'text'          => "{$this->i18n('page')}: " . $this->limit,
                'callback_data' => "/enterPage",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('export'),
                'callback_data' => "/export",
            ],
            [
                'text'          => $this->i18n('import'),
                'callback_data' => "/import",
            ],
        ];
        $backup = array_filter(explode('/', $conf['backup'] ?? ''));
        if (!empty($backup)) {
            if (!empty(strtotime($backup[0])) && !empty(strtotime($backup[1]))) {
                $backup = "{$backup[0]} start / {$backup[1]} period";
            } else {
                $backup = $this->i18n('off') . " {$conf['backup']} - wrong format";
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('backup') . ': ' . ($backup ?: $this->i18n('off')),
                'callback_data' => "/backup",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('autoupdate') . ': ' .  $this->i18n(($conf['autoupdate'] ?? 0) ? 'on' : 'off'),
                'callback_data' => "/autoupdate",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('branches'),
                'callback_data' => "/menu update",
            ],
            [
                'text'          => $this->i18n('restart'),
                'callback_data' => "/restart",
            ],
        ];
        $data[] = [
            [
                'text'          => "{$this->i18n('add')} {$this->i18n('admin')}",
                'callback_data' => "/addadmin",
            ],
        ];
        $file = __DIR__ . '/config.php';
        opcache_invalidate($file);
        require $file;
        foreach ($c['admin'] as $k => $v) {
            $data[] = [
                [
                    'text'          => $this->i18n('delete') . " $v",
                    'callback_data' => "/deladmin $v",
                ],
            ];
        }
        // checks / chat перенесены из главного меню в Settings
        $data[] = [
            [
                'text'          => $this->i18n('checks'),
                'callback_data' => "/checks",
            ],
            [
                'text' => $this->i18n('chat'),
                'url'  => base64_decode('aHR0cHM6Ly90Lm1lLys0RzMtUTRkX3ZGRXhPRGN5'),
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        return [
            'text' => implode("\n", $text),
            'data' => $data,
        ];
    }

    // ---- логи в Loki: объём тома и срок хранения ---------------------------------------

    // вызов docker api через unix-сокет (для мест, где не нужен весь dockerExec)
    protected function dockerHttp(string $url, string $method = 'GET', int $timeout = 60): string
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL              => "http://localhost{$url}",
            CURLOPT_CUSTOMREQUEST    => $method,
            CURLOPT_RETURNTRANSFER   => true,
            CURLOPT_UNIX_SOCKET_PATH => '/var/run/docker.sock',
            CURLOPT_CONNECTTIMEOUT   => 10,
            CURLOPT_TIMEOUT          => $timeout,
        ]);
        $res  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($res === false) {
            throw new Exception("docker api error: {$err}");
        }
        if ($code >= 400) {
            throw new Exception("docker api http {$code}: {$url}");
        }
        return (string) $res;
    }

    // сколько занимает том Loki: /containers/{id}/json -> Mounts(/loki) -> /system/df
    public function lokiVolumeSize(): ?int
    {
        if (!empty($this->lokiSize[0]) && $this->lokiSize[0] + 60 > time()) {
            return $this->lokiSize[1];
        }
        $this->lokiSize = [time(), null];
        if (!file_exists('/var/run/docker.sock')) {
            return null;
        }
        try {
            $http    = fn($u) => $this->dockerHttp($u);
            $id      = $this->getContainerId('loki', $http);
            $inspect = json_decode($this->dockerHttp("/containers/{$id}/json"), true) ?: [];
            $volume  = null;
            foreach ($inspect['Mounts'] ?? [] as $m) {
                if (($m['Destination'] ?? '') === '/loki') {
                    $volume = $m['Name'] ?? null;
                    break;
                }
            }
            if (!$volume) {
                return null;
            }
            // /system/df считает размеры томов; для чужого/неподдерживаемого драйвера Size может быть -1
            $df = json_decode($this->dockerHttp('/system/df'), true) ?: [];
            foreach ($df['Volumes'] ?? [] as $v) {
                if (($v['Name'] ?? '') === $volume) {
                    $size = $v['UsageData']['Size'] ?? null;
                    if (is_numeric($size) && $size >= 0) {
                        $this->lokiSize = [time(), (int) $size];
                    }
                    return $this->lokiSize[1];
                }
            }
        } catch (Throwable $e) {
            // нет доступа к docker api / том не найден — на экране покажем «n/a»
        }
        return null;
    }

    // перезапуск контейнера через docker api (Loki перечитывает retention только на старте)
    public function restartContainer(string $service, int $timeout = 10): bool
    {
        if (!file_exists('/var/run/docker.sock')) {
            return false;
        }
        try {
            $http = fn($u) => $this->dockerHttp($u);
            $id   = $this->getContainerId($service, $http);
            $this->dockerHttp("/containers/{$id}/restart?t={$timeout}", 'POST', $timeout + 30);
            $this->containers = [];
            return true;
        } catch (Throwable $e) {
            $this->dockerExecError($service, 'restart', $e->getMessage());
            return false;
        }
    }

    // срок хранения логов в днях: retention_period из config/loki.yaml (168h -> 7)
    public function lokiRetentionDays(): int
    {
        $yaml = (string) @file_get_contents('/config/loki.yaml');
        if (preg_match('~^[ \t]*retention_period:[ \t]*(\d+)h~m', $yaml, $m)) {
            return max(1, (int) round((int) $m[1] / 24));
        }
        return 0;
    }

    // пишем новый retention_period в config/loki.yaml и перезапускаем loki, чтобы он его прочитал
    public function applyLokiRetention(int $days): bool
    {
        $days = max(1, min(3650, $days));
        $file = '/config/loki.yaml';
        $yaml = (string) @file_get_contents($file);
        if ($yaml === '') {
            $this->dockerExecError('loki', 'retention', '/config/loki.yaml not readable');
            return false;
        }
        $new = preg_replace('~^([ \t]*retention_period:[ \t]*)\S+~m', '${1}' . ($days * 24) . 'h', $yaml, 1, $cnt);
        if ($cnt !== 1 || file_put_contents($file, $new) === false) {
            $this->dockerExecError('loki', 'retention', 'retention_period not found in /config/loki.yaml');
            return false;
        }
        return $this->restartContainer('loki');
    }

    // экран «логи (loki)»: занято место, срок хранения, кнопки-пресеты и своё число дней
    public function lokiMenu(?string $notice = null)
    {
        $days   = $this->lokiRetentionDays();
        $size   = $this->lokiVolumeSize();
        $text   = [];
        $text[] = 'Settings -> ' . $this->i18n('logs') . ': ' . $this->i18n('logs retention');
        $text[] = '';
        $text[] = $this->i18n('logs') . ': ' . (is_null($size) ? 'n/a' : $this->sizeFormat($size));
        $text[] = $this->i18n('logs retention') . ': ' . ($days > 0 ? $days . 'd' : $this->i18n('off'));
        $text[] = 'loki: ' . $this->i18n($this->serviceRunning('loki') ? 'on' : 'off');
        $text[] = '';
        $text[] = $this->i18n('logs retention hint');
        if (!empty($notice)) {
            $text[] = '';
            $text[] = $notice;
        }
        $row = [];
        foreach ([1, 3, 7, 14, 30] as $d) {
            $row[] = [
                'text'          => ($d === $days ? '• ' : '') . $d,
                'callback_data' => "/lokiRetention $d",
            ];
        }
        $data   = [$row];
        $data[] = [
            [
                'text'          => $this->i18n('custom'),
                'callback_data' => '/lokiRetentionCustom',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => '/menu config',
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text),
            $data,
        );
    }

    // нажатие пресета срока хранения
    public function lokiRetentionSet($days)
    {
        $days = (int) $days;
        $ok   = $this->applyLokiRetention($days);
        sleep(2);   // Loki поднимается пару секунд — успеваем показать актуальный статус
        $this->lokiMenu($ok ? sprintf($this->i18n('logs retention applied'), $days) : $this->i18n('logs retention failed'));
    }

    // кнопка «своё число»: спрашиваем дни ответом на сообщение
    public function lokiRetentionAsk()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} " . $this->i18n('logs retention prompt'),
            $this->input['message_id'],
            reply: $this->i18n('logs retention prompt'),
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setLokiRetention',
            'args'           => [],
        ];
    }

    // ответ пользователя на «своё число» дней
    public function setLokiRetention($text)
    {
        $text = trim((string) $text);
        if (!preg_match('~^\d+$~', $text) || (int) $text < 1 || (int) $text > 3650) {
            $this->send($this->input['chat'], $this->i18n('wrong format'), $this->input['message_id']);
            sleep(2);
            $this->lokiMenu($this->i18n('logs retention prompt'));
            return;
        }
        $days = (int) $text;
        $ok   = $this->applyLokiRetention($days);
        sleep(2);
        $this->lokiMenu($ok ? sprintf($this->i18n('logs retention applied'), $days) : $this->i18n('logs retention failed'));
    }

    public function ports($notice = null)
    {
        $text[] = 'Settings -> Ports';
        if (!is_null($notice)) {
            $text[] = htmlspecialchars((string) $notice);
        }
        $text[] = $this->i18n('ports apply note');
        $f      = '/docker/compose';
        $c      = yaml_parse_file($f)['services'];
        $pac = $this->getPacConf();
        $data   = [
            [[
                'text'          => $this->i18n($c['wg'] ? 'on' : 'off') . ' ' . explode(':', $c['wg']['ports'][0])[0] . ' Wireguard',
                'callback_data' => "/changePort wg",
            ]],
            [[
                'text'          => $this->i18n($c['wg1'] ? 'on' : 'off') . ' ' . explode(':', $c['wg1']['ports'][0])[0] . ' Wireguard',
                'callback_data' => "/changePort wg1",
            ]],
            [[
                'text'          => $this->i18n($c['tg'] ? 'on' : 'off') . ' ' . explode(':', $c['tg']['ports'][0])[0] . ' MTProto ',
                'callback_data' => "/changePort tg",
            ]],
            [[
                'text'          => $this->i18n($c['ad'] ? 'on' : 'off') . ' 853 AdguardHome DoT',
                'callback_data' => "/hidePort ad",
            ]],
            [[
                'text'          => $this->i18n($c['ss'] ? 'on' : 'off') . ' ' .  explode(':', $c['ss']['ports'][0])[0] . ' Shadowsocks',
                'callback_data' => "/changePort ss",
            ]],
            [[
                'text'          => $this->i18n($c['dnstt'] ? 'on' : 'off') . ' 53 dnstt',
                'callback_data' => "/hidePort dnstt",
            ]],
            [[
                'text'          => $this->i18n($c['hy'] ? 'on' : 'off') . ' ' . explode(':', $c['hy']['ports'][0])[0] . ' hysteria',
                'callback_data' => "/changePort hy",
            ]],
            [[
                // клиент ходит в TURN-серверы VK, а они шлют DTLS на этот UDP-порт
                'text'          => $this->i18n($c['turn'] ? 'on' : 'off') . ' 56000 ' . $this->i18n('turn'),
                'callback_data' => "/hidePort turn",
            ]],
        ];
        if (!empty($pac['restart'])) {
            $data[] = [
                [
                    'text'          => $this->i18n('restart'),
                    'callback_data' => "/restart",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function hidePort($container)
    {
        $ports = [
            'ad'    => '853:853',
            'dnstt' => '53:53/udp',
            'turn'  => '56000:56000/udp',
        ];
        $f = '/docker/compose';
        $content = file_exists($f) ? file_get_contents($f) : '';

        // Находим все сервисы с !override для ports
        $overrides = [];
        if (preg_match_all('/(\w+):\s*\n\s+ports:\s*!override/m', $content, $matches)) {
            foreach ($matches[1] as $service) {
                $overrides[$service] = true;
            }
        }

        // Парсим YAML
        $c = $content ? yaml_parse($content) : [];

        // Изменяем структуру
        $enabled = !empty($c['services'][$container]);
        if ($enabled) {
            unset($c['services'][$container]);
        } else {
            $c['services'][$container]['ports'][] = $ports[$container];
        }

        // Записываем обратно
        if (empty($c['services'])) {
            file_put_contents($f, '');
        } else {
            $yaml = yaml_emit($c);
            // Восстанавливаем !override для ports тех сервисов где он был
            foreach ($overrides as $service => $val) {
                // Заменяем "ports:" на "ports: !override" для конкретного сервиса
                $yaml = preg_replace(
                    '/(' . preg_quote($service, '/') . ':\s*\n\s+)ports:/m',
                    '${1}ports: !override',
                    $yaml
                );
            }
            file_put_contents($f, $yaml);
        }

        // применяем сразу: Docker не меняет порты у запущенного контейнера, поэтому
        // пересоздаём только его (бот и остальные сервисы не трогаем)
        $applied = $enabled ? null : (int) explode(':', $ports[$container])[0];
        $res     = $this->applyPortToContainer($container, $applied, $this->ports[$container] ?? null);

        $pac = $this->getPacConf();
        if (empty($res['ok'])) {
            $pac['restart'] = 1;
        } else {
            unset($pac['restart']);
        }
        $this->setPacConf($pac);
        $this->ports(empty($res['ok'])
            ? '✕ ' . $this->i18n('port apply failed') . ': ' . $res['err']
            : '✓ ' . $this->i18n('port applied'));
    }

    public function setPort($port, $container)
    {
        $port  = (int) $port;
        $ports = $this->ports;
        $f = '/docker/compose';
        $content = file_exists($f) ? file_get_contents($f) : '';

        // Находим все сервисы с !override для ports
        $overrides = [];
        if (preg_match_all('/(\w+):\s*\n\s+ports:\s*!override/m', $content, $matches)) {
            foreach ($matches[1] as $service) {
                $overrides[$service] = true;
            }
        }

        // Парсим YAML
        $c = $content ? yaml_parse($content) : [];

        // Изменяем структуру
        if (!empty($port) && is_numeric($port) && $port != 443 && $port != 80) {
            $c['services'][$container]['ports'] = ["$port:$ports[$container]"];
        } else {
            unset($c['services'][$container]);
        }

        // Записываем обратно
        if (empty($c['services'])) {
            file_put_contents($f, '');
        } else {
            $yaml = yaml_emit($c);
            // Восстанавливаем !override для ports тех сервисов где он был
            foreach ($overrides as $service => $val) {
                // Заменяем "ports:" на "ports: !override" для конкретного сервиса
                $yaml = preg_replace(
                    '/(' . preg_quote($service, '/') . ':\s*\n\s+)ports:/m',
                    '${1}ports: !override',
                    $yaml
                );
            }
            file_put_contents($f, $yaml);
        }

        // применяем сразу: Docker не меняет порты у запущенного контейнера, поэтому
        // пересоздаём только его (бот и остальные сервисы не трогаем)
        $applied = (!empty($port) && is_numeric($port) && $port != 443 && $port != 80) ? (int) $port : null;
        $res     = $this->applyPortToContainer($container, $applied, $this->ports[$container] ?? null);

        $pac = $this->getPacConf();
        if (empty($res['ok'])) {
            $pac['restart'] = 1;
        } else {
            unset($pac['restart']);
        }
        $this->setPacConf($pac);
        $this->ports(empty($res['ok'])
            ? '✕ ' . $this->i18n('port apply failed') . ': ' . $res['err']
            : '✓ ' . $this->i18n('port applied'));
    }

    // разовый сбой транспорта (перезапуск демона, таймаут сокета) не должен ронять пересоздание
    protected function retryTransport(callable $fn)
    {
        try {
            return $fn();
        } catch (Exception $e) {
            if (!preg_match('~Connection reset|Connection refused|Failed to connect|timed out|Empty reply~i', $e->getMessage())) {
                throw $e;
            }
            usleep(700000);
            return $fn();
        }
    }

    // Docker не умеет менять опубликованные порты у запущенного контейнера, поэтому
    // пересоздаём только его: конфиг/монтирования/сеть/статический ip берём из inspect,
    // меняем лишь HostConfig.PortBindings. Бот и остальные сервисы не перезапускаются.
    public function applyPortToContainer($service, $hostPort, $spec = null)
    {
        $sock = '/var/run/docker.sock';
        if (!file_exists($sock)) {
            return ['ok' => false, 'err' => 'docker socket not found'];
        }

        $http = function ($url, $method = 'GET', $payload = null) use ($sock) {
            $ch   = curl_init();
            $opts = [
                CURLOPT_URL              => "http://localhost{$url}",
                CURLOPT_CUSTOMREQUEST    => $method,
                CURLOPT_RETURNTRANSFER   => true,
                CURLOPT_UNIX_SOCKET_PATH => $sock,
                CURLOPT_CONNECTTIMEOUT   => 10,
                CURLOPT_TIMEOUT          => 60,
            ];
            if (!is_null($payload)) {
                $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
                $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
            } elseif ($method !== 'GET') {
                // POST/DELETE без тела: без Content-Length демон продолжает ждать body и висит
                $opts[CURLOPT_POSTFIELDS] = '';
            }
            curl_setopt_array($ch, $opts);
            $res  = curl_exec($ch);
            $err  = curl_error($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($res === false) {
                throw new Exception("docker api error: {$err}");
            }
            if ($code >= 400) {
                $msg = json_decode((string) $res, true)['message'] ?? '';
                throw new Exception("docker api http {$code}: {$url}" . ($msg ? " ({$msg})" : ''));
            }
            return (string) $res;
        };

        try {
            // контейнер сервиса (в т.ч. остановленный), приоритет — свой compose-проект
            $filters = rawurlencode(json_encode(['label' => ["com.docker.compose.service={$service}"]]));
            $workdir = getenv('COMPOSE_WORKDIR');
            $found   = null;
            foreach (json_decode($http("/containers/json?all=1&filters={$filters}"), true) ?: [] as $item) {
                if (empty($item['Id'])) {
                    continue;
                }
                if (!empty($workdir) && ($item['Labels']['com.docker.compose.project.working_dir'] ?? '') === $workdir) {
                    $found = $item;
                    break;
                }
                $found = $found ?: $item;
            }
            if (empty($found)) {
                throw new Exception("container not found for service: {$service}");
            }

            $id      = $found['Id'];
            $inspect = json_decode($http("/containers/{$id}/json"), true) ?: [];
            $name    = ltrim((string) ($inspect['Name'] ?? ''), '/');
            if (empty($inspect['Config']['Image']) || $name === '') {
                throw new Exception('can not read container config');
            }

            // ── PortBindings: внешний порт меняем, внутренний оставляем как был ──
            $exposed  = (array) ($inspect['Config']['ExposedPorts'] ?? []);
            $bindings = (array) ($inspect['HostConfig']['PortBindings'] ?? []);
            // docker ждёт объект в значении: {"80/tcp":{}}, а php-массив даёт [] и получаем 400
            foreach ($exposed as $key => $value) {
                $exposed[$key] = new stdClass();
            }
            $new      = [];
            if (!is_null($hostPort)) {
                $hostPort = (int) $hostPort;
                foreach ($bindings as $key => $b) {
                    $new[$key] = [['HostIp' => (string) ($b[0]['HostIp'] ?? ''), 'HostPort' => (string) $hostPort]];
                }
                if (empty($new)) {
                    // сервис раньше не публиковался — внутренний порт берём из карты портов
                    $specKey = (string) ($spec ?: ($this->ports[$service] ?? ''));
                    if ($specKey === '') {
                        throw new Exception("unknown container port for service: {$service}");
                    }
                    [$cport, $proto] = array_pad(explode('/', $specKey, 2), 2, 'tcp');
                    $key             = (int) $cport . '/' . $proto;
                    $new[$key]       = [['HostIp' => '', 'HostPort' => (string) $hostPort]];
                    $exposed[$key]   = new stdClass();
                }
            }

            // HostConfig собираем по белому списку: эхо всего inspect ломается на пустых map
            // (php отдаёт [], а демон ждёт {}), плюс лишние поля тут не нужны
            $hc       = (array) ($inspect['HostConfig'] ?? []);
            $hostConf = [
                'Binds'          => (array) ($hc['Binds'] ?? []),
                'PortBindings'   => (object) $new,
                'RestartPolicy'  => $hc['RestartPolicy'] ?? ['Name' => 'no', 'MaximumRetryCount' => 0],
                'NetworkMode'    => $hc['NetworkMode'] ?? 'default',
                'Ulimits'        => (array) ($hc['Ulimits'] ?? []),
                'LogConfig'      => [
                    'Type'   => $hc['LogConfig']['Type'] ?? 'json-file',
                    'Config' => (object) ($hc['LogConfig']['Config'] ?? []),
                ],
                'ExtraHosts'     => (array) ($hc['ExtraHosts'] ?? []),
                'Dns'            => (array) ($hc['Dns'] ?? []),
                'DnsOptions'     => (array) ($hc['DnsOptions'] ?? []),
                'DnsSearch'      => (array) ($hc['DnsSearch'] ?? []),
                'CapAdd'         => (array) ($hc['CapAdd'] ?? []),
                'CapDrop'        => (array) ($hc['CapDrop'] ?? []),
                'Devices'        => (array) ($hc['Devices'] ?? []),
                'SecurityOpt'    => (array) ($hc['SecurityOpt'] ?? []),
                'Links'          => (array) ($hc['Links'] ?? []),
                'VolumesFrom'    => (array) ($hc['VolumesFrom'] ?? []),
                'GroupAdd'       => (array) ($hc['GroupAdd'] ?? []),
                'Privileged'     => (bool) ($hc['Privileged'] ?? false),
                'ReadonlyRootfs' => (bool) ($hc['ReadonlyRootfs'] ?? false),
                'Init'           => (bool) ($hc['Init'] ?? false),
            ];
            if (!empty($hc['Sysctls'])) {
                $hostConf['Sysctls'] = (object) $hc['Sysctls'];
            }
            if (!empty($hc['Tmpfs'])) {
                $hostConf['Tmpfs'] = (object) $hc['Tmpfs'];
            }
            foreach (['Memory', 'MemorySwap', 'NanoCpus', 'CpuShares', 'CpuQuota', 'CpuPeriod', 'ShmSize', 'PidsLimit', 'OomScoreAdj'] as $resource) {
                if (!empty($hc[$resource])) {
                    $hostConf[$resource] = $hc[$resource];
                }
            }

            $config = [
                'Hostname'     => (string) ($inspect['Config']['Hostname'] ?? ''),
                'Domainname'   => (string) ($inspect['Config']['Domainname'] ?? ''),
                'User'         => (string) ($inspect['Config']['User'] ?? ''),
                'Env'          => (array) ($inspect['Config']['Env'] ?? []),
                'Cmd'          => $inspect['Config']['Cmd'] ?? null,
                'Entrypoint'   => $inspect['Config']['Entrypoint'] ?? null,
                'Image'        => (string) $inspect['Config']['Image'],
                'Labels'       => (object) ((array) ($inspect['Config']['Labels'] ?? [])),
                'WorkingDir'   => (string) ($inspect['Config']['WorkingDir'] ?? ''),
                'ExposedPorts' => (object) $exposed,
                'HostConfig'   => $hostConf,
            ];
            if (!empty($inspect['Config']['StopSignal'])) {
                $config['StopSignal'] = $inspect['Config']['StopSignal'];
            }
            if (!empty($inspect['Config']['StopTimeout'])) {
                $config['StopTimeout'] = $inspect['Config']['StopTimeout'];
            }
            if (!empty($inspect['Config']['Healthcheck']['Test'])) {
                $config['Healthcheck'] = $inspect['Config']['Healthcheck'];
            }

            // сеть и статический ip: адрес освобождается после удаления старого контейнера
            $endpoints = [];
            foreach ((array) ($inspect['NetworkSettings']['Networks'] ?? []) as $net => $netCfg) {
                $ep = [];
                if (!empty($netCfg['IPAMConfig']['IPv4Address'])) {
                    $ep['IPAMConfig'] = ['IPv4Address' => $netCfg['IPAMConfig']['IPv4Address']];
                }
                if (!empty($netCfg['Aliases'])) {
                    $ep['Aliases'] = $netCfg['Aliases'];
                }
                if ($ep) {
                    $endpoints[$net] = $ep;
                }
            }
            if (!empty($endpoints)) {
                $config['NetworkingConfig'] = ['EndpointsConfig' => $endpoints];
            }

            // ── пересоздание: stop → remove → create → start (с откатом на прежние порты) ──
            $timeout = (int) ($inspect['Config']['StopTimeout'] ?? 10);
            $this->retryTransport(function () use ($http, $id, $timeout) {
                try {
                    $http("/containers/{$id}/stop?t={$timeout}", 'POST');
                } catch (Exception $e) {
                    // уже остановлен — это не ошибка
                    if (stripos($e->getMessage(), 'is not running') === false) {
                        throw $e;
                    }
                }
            });
            $this->retryTransport(function () use ($http, $id) {
                try {
                    $http("/containers/{$id}?force=1&v=0", 'DELETE');
                } catch (Exception $e) {
                    // уже удалён предыдущей попыткой — это не ошибка
                    if (stripos($e->getMessage(), 'No such container') === false) {
                        throw $e;
                    }
                }
            });

            $create = function (array $payload) use ($http, $name) {
                $id = $this->retryTransport(function () use ($http, $name, $payload) {
                    $created = json_decode($http('/containers/create?name=' . rawurlencode($name), 'POST', $payload), true) ?: [];
                    if (empty($created['Id'])) {
                        throw new Exception('container create failed');
                    }
                    return $created['Id'];
                });
                $this->retryTransport(function () use ($http, $id) {
                    $http("/containers/{$id}/start", 'POST');
                });
                return $id;
            };

            try {
                $newId = $create($config);
            } catch (Exception $e) {
                // откат: поднимаем контейнер с прежним маппингом портов
                $rollback                               = $config;
                $rollback['HostConfig']['PortBindings'] = (object) $bindings;
                $rollback['ExposedPorts']               = (object) $exposed;
                try {
                    $create($rollback);
                } catch (Exception $e2) {
                    $this->containers = [];
                    return ['ok' => false, 'err' => $e->getMessage() . ' / rollback failed: ' . $e2->getMessage()];
                }
                $this->containers = [];
                return ['ok' => false, 'err' => $e->getMessage()];
            }

            $this->containers = [];
            return ['ok' => true, 'err' => '', 'id' => $newId];
        } catch (Exception | Error $e) {
            $this->containers = [];
            return ['ok' => false, 'err' => $e->getMessage()];
        }
    }

    public function branches()
    {
        exec('git -C / branch -r', $m);
        array_shift($m);
        foreach ($m as $k => $v) {
            $data[] = [
                [
                    'text'          => $v,
                    'callback_data' => "/changeBranch $k",
                ]
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu update",
            ]
        ];
        $this->update($this->input['from'], $this->input['message_id'], 'branches', $data);
    }

    public function changeBranch($i)
    {
        exec('git -C / branch -r', $m);
        array_shift($m);
        foreach ($m as $k => $v) {
            if ($i == $k) {
                file_put_contents('/update/branch', trim(str_replace('origin/', '', $v)));
            }
        }
        $this->menu('update');
    }

    // логи контейнера через Docker API — то же, что показывает `docker logs` (stdout+stderr).
    // Файлов в /logs больше нет, но docker хранит хвост логов каждого контейнера
    // (json-file, max-size из docker-compose) — из него и читаем: анализ IP, ip_limit, IP-бан.
    // $tail — сколько последних строк взять (0 — всё, что есть), $since — RFC3339/unix (только
    // новые строки), $timestamps — добавить метку времени docker в начало каждой строки.
    public function containerLogs(string $service, int $tail = 0, $since = null, bool $timestamps = false, bool $cache = true): string
    {
        $key = "{$service}|{$tail}|" . ($since ?? '') . '|' . (int) $timestamps;
        if ($cache && $since === null && !empty($this->logCache[$key]) && $this->logCache[$key][1] > time()) {
            return $this->logCache[$key][0];
        }
        $sock = '/var/run/docker.sock';
        if (!file_exists($sock)) {
            return '';
        }
        $http = function ($url, $method = 'GET', $payload = null, $timeout = 120) use ($sock) {
            $ch   = curl_init();
            $opts = [
                CURLOPT_URL              => "http://localhost{$url}",
                CURLOPT_CUSTOMREQUEST    => $method,
                CURLOPT_RETURNTRANSFER   => true,
                CURLOPT_UNIX_SOCKET_PATH => $sock,
                CURLOPT_CONNECTTIMEOUT   => 10,
                CURLOPT_TIMEOUT          => $timeout,
            ];
            if (!is_null($payload)) {
                $opts[CURLOPT_POSTFIELDS] = is_string($payload) ? $payload : json_encode($payload);
                $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
            }
            curl_setopt_array($ch, $opts);
            $res  = curl_exec($ch);
            $err  = curl_error($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($res === false) {
                throw new Exception("docker api error: {$err}");
            }
            if ($code >= 400) {
                throw new Exception("docker api http {$code}: {$url}");
            }
            return (string) $res;
        };
        try {
            $id = $this->getContainerId($service, $http);
            $q  = 'stdout=1&stderr=1';
            if ($tail > 0) {
                $q .= "&tail={$tail}";
            }
            if ($since !== null) {
                $q .= '&since=' . rawurlencode((string) $since);
            }
            if ($timestamps) {
                $q .= '&timestamps=1';
            }
            $raw = $http("/containers/{$id}/logs?{$q}");
        } catch (Throwable $e) {
            // контейнер может быть не запущен (например, hysteria выключена) — это не ошибка
            return '';
        }
        // поток docker: кадр = 8 байт заголовка (тип, 3 байта паддинга, длина BE) + данные
        $out    = '';
        $offset = 0;
        $len    = strlen($raw);
        while ($offset + 8 <= $len) {
            $type = ord($raw[$offset]);
            $size = unpack('N', substr($raw, $offset + 4, 4))[1];
            if ($offset + 8 + $size > $len) {
                break;
            }
            if ($type === 1 || $type === 2) {
                $out .= substr($raw, $offset + 8, $size);
            }
            $offset += 8 + $size;
        }
        if ($cache && $since === null) {
            $this->logCache[$key] = [$out, time() + 5];
        }
        return $out;
    }

    // строки логов контейнера (без пустых) — для построчного разбора
    public function containerLogLines(string $service, int $tail = 20000): array
    {
        $lines = [];
        foreach (explode("\n", $this->containerLogs($service, $tail)) as $line) {
            $line = rtrim($line, "\r");
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        return $lines;
    }
    public function selfUpdate()
    {
        $ip                         = getenv('IP');
        $rm                         = explode(':', trim(@file_get_contents('/update/reload_message')));
        $m                          = @file_get_contents('/update/message');
        $this->input['chat']        = $rm[0] ?: false;
        $this->input['message_id']  = (int) ($rm[1] ?? 0);
        $this->input['callback_id'] = $this->input['message_id'] ?: false;
        if (file_exists($this->update)) {
            $this->selfupdate = true;
            if (!empty($m)) {
                $this->send($this->input['chat'], "<pre>$m</pre>", $this->input['message_id']);
            }
            $r = $this->send($this->input['chat'], "import settings");
            $this->input['message_id']  = $r['result']['message_id'] ?? false;
            $this->input['callback_id'] = $r['result']['message_id'] ?? false;
            try {
                $this->importFile($this->update);
            } catch (Throwable $e) {
                // файл не удаляем — импорт можно повторить
                $this->send($this->input['chat'], 'import failed: ' . $e->getMessage());
                return;
            }
            unlink($this->update);
        }
        file_put_contents('/update/message', '');
        file_put_contents('/update/reload_message', '');
        $pac = $this->getPacConf();
        unset($pac['restart']);
        $this->setPacConf($pac);
    }

    public function backup()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter like: start / period",
            $this->input['message_id'],
            reply: 'enter like: now / 12 hours',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setBackup',
            'args'           => [],
        ];
    }

    public function changeFakeDomain()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter domain",
            $this->input['message_id'],
            reply: 'enter domain',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setFakeDomain',
            'args'           => [],
        ];
    }

    public function changeTGDomain()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter domain",
            $this->input['message_id'],
            reply: 'enter domain',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setTelegramDomain',
            'args'           => [],
        ];
    }

    public function changeTGAdtag()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter adtag or 0 for disable",
            $this->input['message_id'],
            reply: 'enter adtag or 0 for disable',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setTelegramAdtag',
            'args'           => [],
        ];
    }

    public function setFakeDomain($domain, $self = false)
    {
        $c = $this->getXray();
        $p = $this->getPacConf();
        $c['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0] = $domain;
        $c['inbounds'][0]['streamSettings']['realitySettings']['dest'] = $self ? "10.10.1.2:443" : "$domain:443";
        $p['reality']['domain'] = $domain;
        $p['reality']['destination'] = $self ? "10.10.1.2:443" : "$domain:443";
        $this->setPacConf($p);
        $this->restartXray($c);
        $this->setUpstreamDomain($domain);
        $this->xray();
    }

    public function selfFakeDomain()
    {
        $c = $this->getPacConf();
        if (!empty($c['domain'])) {
            $this->setFakeDomain($c['domain'], 1);
        } else{
            $this->answer($this->input['callback_id'], 'empty domain', true);
        }
    }

    // xray печатает ключи по-разному: "Private key/Public key" (старые версии),
    // "PrivateKey/Password" (v25) и "PrivateKey/Password (PublicKey)" (v26+)
    public function parseX25519($out)
    {
        $out     = (string) $out;
        $private = preg_match('~^Private\s?Key:\s*(\S+)~mi', $out, $m) ? $m[1] : '';
        $public  = preg_match('~^(?:Password(?:\s*\(\s*Public\s?Key\s*\))?|Public\s?Key):\s*(\S+)~mi', $out, $m) ? $m[1] : '';

        return [$private, $public];
    }

    public function changeTransport($transport)
    {
        $p = $this->getPacConf();
        $x = $this->getXray();
        $h = $this->getHashBot();

        // фейк-домен по умолчанию: yandex.ru как донор не годится — он рвёт ClientHello
        // с post-quantum keyshare (X25519MLKEM768), который шлют современные клиенты
        // (X25519 проходит, X25519MLKEM768 → RST). Ядро само предупреждает про такой target.
        $p['reality']['domain']      = $p['reality']['domain'] ?: 'www.microsoft.com';
        $p['reality']['destination'] = $p['reality']['destination'] ?: $p['reality']['domain'] . ':443';
        $p['transport'] = $transport;

        $p['reality']['domain']      = $x['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0] ?? $p['reality']['domain'];
        $p['reality']['destination'] = $x['inbounds'][0]['streamSettings']['realitySettings']['dest'] ?? $p['reality']['destination'];
        $p['reality']['shortId']     = $x['inbounds'][0]['streamSettings']['realitySettings']['shortIds'][0] ?? $p['reality']['shortId'];

        if (empty($p['xray'])) {
            $keys   = '';
            $public = '';

            // приватный ключ уже сохранен — выводим из него публичный, чтобы не менять пару и не ломать выданные ссылки
            if (!empty($p['reality']['privateKey'])) {
                $keys = $this->dockerExecOut('xray x25519 -i ' . escapeshellarg($p['reality']['privateKey']), 'xr');
                [, $public] = $this->parseX25519($keys);
            }

            // не вышло — генерируем новую пару (старые ссылки и так были нерабочими: в pbk подставлялась пустая строка)
            if (empty($public)) {
                $keys = $this->dockerExecOut('xray x25519', 'xr');
                [$private, $public] = $this->parseX25519($keys);
                if (!empty($private) && !empty($public)) {
                    $p['reality']['privateKey'] = $private;
                    $p['reality']['shortId']    = trim($this->dockerExecOut('openssl rand -hex 8', 'xr'));
                } else {
                    $public = '';
                }
            }

            // пустой ключ в pac.json не пишем — иначе ссылка и подписки уйдут без pbk
            if (empty($public)) {
                $this->dockerExecError('xr', 'xray x25519', "can not parse public key from: {$keys}");
            } else {
                $p['xray'] = $public;
            }
        }


        switch ($transport) {
            case 'xhttp':
                foreach ($x['inbounds'][0]['settings']['clients'] as $k => $v) {
                    unset($x['inbounds'][0]['settings']['clients'][$k]['flow']);
                }
                $x['inbounds'][0]['streamSettings'] = [
                    "network"       => "xhttp",
                    "xhttpSettings" => [
                        "mode"  => "auto",
                        "path"  => "/ws$h",
                        "extra" => [
                            "noSSEHeader"          => true,
                            "xPaddingBytes"        => "100-1000",
                            "scMaxBufferedPosts"   => 30,
                            "scMaxEachPostBytes"   => 1000000,
                            "scStreamUpServerSecs" => "20-80"
                        ]
                    ]
                ];
                break;

            case 'Reality':
                foreach ($x['inbounds'][0]['settings']['clients'] as $k => $v) {
                    $x['inbounds'][0]['settings']['clients'][$k]['flow'] = 'xtls-rprx-vision';
                }
                $x['inbounds'][0]['streamSettings'] = [
                    "network"         => "tcp",
                    "realitySettings" => [
                        "dest"         => $p['reality']['destination'] ?: $x['inbounds'][0]['streamSettings']['realitySettings']['dest'],
                        "maxClientVer" => "",
                        "maxTimeDiff"  => 0,
                        "minClientVer" => "",
                        "privateKey"   => ($p['reality']['privateKey'] ?? '') ?: ($x['inbounds'][0]['streamSettings']['realitySettings']['privateKey'] ?? ''),
                        "serverNames"  => [
                            $p['reality']['domain'] ?: $x['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0]
                        ],
                        "shortIds" => [$p['reality']['shortId'] ?: ($x['inbounds'][0]['streamSettings']['realitySettings']['shortIds'][0] ?? '')],
                        "show"     => false,
                        "xver"     => 0
                    ],
                    "tcpSettings" => [
                        "acceptProxyProtocol" => true
                    ],
                    "sockopt" => [
                        "acceptProxyProtocol" => true
                    ],
                    "security" => "reality"
                ];
                break;

            default:
                $x['inbounds'][0]['streamSettings'] = [
                    "network"    => "ws",
                    "wsSettings" => [
                        "path" => "/ws$h"
                    ]
                ];
                foreach ($x['inbounds'][0]['settings']['clients'] as $k => $v) {
                    unset($x['inbounds'][0]['settings']['clients'][$k]['flow']);
                }
                break;
        }

        $this->setUpstreamDomain($transport == 'Reality'
            ? ($p['reality']['domain'] ?: $x['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0])
            : 't'
        );
        $this->setPacConf($p);
        $this->restartXray($x);
        $this->xray();
    }

    public function setBackup($text)
    {
        $text = trim($text);
        $c    = $this->getPacConf();
        if (empty($text)) {
            $c['backup'] = '';
        } else {
            [$start, $period] = explode('/', $text);
            if (!empty(strtotime($start)) && !empty(strtotime($period))) {
                $c['backup'] = implode(' / ', [date('Y-m-d H:i', strtotime($start)), trim($period)]);
            } else {
                $this->send($this->input['from'], $this->input['message'] . ' - wrong format');
            }
        }
        if ($c['pinbackup']) {
            $this->pinAdmin($c['pinbackup'], 1);
            $c['pinbackup'] = '';
        }
        $this->setPacConf($c);
        $this->menu('config');
    }

    public function debug()
    {
        $file = __DIR__ . '/config.php';
        require $file;
        $c['debug'] = !$c['debug'];
        file_put_contents($file, "<?php\n\n\$c = " . var_export($c, true) . ";\n");
        $this->menu('config');
    }

    public function getStatusPeer(string $publickey, array $peers)
    {
        foreach ($peers as $k => $v) {
            if ($v['peer'] == $publickey) {
                return $v;
            }
        }
    }

    // 0 / 1 — номер инстанса: явный аргумент, иначе выбранный в меню (pac.json)
    public function wgInstance(?int $instance = null): int
    {
        if ($instance === 0 || $instance === 1) {
            return $instance;
        }
        return ((int) ($this->getPacConf()['wg_instance'] ?? 0)) === 1 ? 1 : 0;
    }

    // 'wg' | 'wg1' — имя сервиса в docker compose
    public function wgName(?int $instance = null): string
    {
        return $this->wgInstance($instance) ? 'wg1' : 'wg';
    }

    // '' | 'wg1_' — префикс ключей в pac.json
    public function wgKey(?int $instance = null): string
    {
        return $this->wgInstance($instance) ? 'wg1_' : '';
    }

    // совместимость: $k = true возвращает префикс, иначе имя контейнера
    public function getInstanceWG($k = false, ?int $instance = null)
    {
        return $k ? $this->wgKey($instance) : $this->wgName($instance);
    }

    public function readConfig(?int $instance = null)
    {
        $r = $this->dockerExecOut('cat /etc/wireguard/wg0.conf', $this->wgName($instance));
        $r = explode(PHP_EOL, $r);
        $r = array_filter($r);
        $data = [];
        $d    = [];
        $i = 0;
        foreach ($r as $k => $v) {
            if (preg_match('~\[(.+)\]~', $v, $m)) {
                $i++;
                if ($m[1] == 'Interface') {
                    $data[$i]['type'] = 'interface';
                } else {
                    $data[$i]['type'] = 'peer';
                }
            } else {
                $t = explode('=', $v, 2);
                $data[$i][trim($t[0])] = trim($t[1]);
            }
        }
        foreach ($data as $v) {
            $type = $v['type'];
            unset($v['type']);
            if ($type == 'interface') {
                $d['interface'] = $v;
            } else {
                $d['peers'][] = $v;
            }
        }
        return $d;
    }

    public function nginxGetTypeCert()
    {
        $conf = $this->dockerExecOut('cat /etc/nginx/nginx.conf', 'ng');
        preg_match("/#~([^\s]+)/", $conf, $m);
        return $m[1] ?? '';
    }

    public function readStatus(?int $instance = null)
    {
        $r = $this->dockerExecOut($this->getWGType(0, $instance), $this->wgName($instance));
        $r = explode(PHP_EOL, $r);
        $r = array_filter($r);
        $data = [];
        $d    = [];
        $i = 0;
        foreach ($r as $k => $v) {
            if (preg_match('~^(interface|peer):~', $v, $m)) {
                $i++;
                if ($m[1] == 'interface') {
                    $data[$i]['type'] = 'interface';
                } else {
                    $data[$i]['type'] = 'peer';
                }
            }
            $t = explode(':', $v, 2);
            $data[$i][trim($t[0])] = trim($t[1]);
        }
        foreach ($data as $v) {
            $type = $v['type'];
            unset($v['type']);
            if ($type == 'interface') {
                $d['interface'] = $v;
            } else {
                $d['peers'][] = $v;
            }
        }
        return $d;
    }

    public function getName(array $a): string
    {
        $name = '';
        foreach ($a as $k => $v) {
            if (preg_match('~^#.*name$~', $k)) {
                $name = $v;
            }
        }
        $name = $name ?: $a['AllowedIPs'] ?: $a['Address'];
        return $name;
    }

    public function createConfig($data, ?int $instance = null)
    {
        $pac    = $this->getPacConf();
        $key    = $this->wgKey($instance);
        $data['interface'] = $data['interface'] ?? [];
        $conf   = ["[Interface]"];
        if (empty($data['interface']['ListenPort'])) {
            if (empty($data['interface']['DNS'])) {
                $data['interface']['DNS'] = ($pac[$key . 'dns'] ?? '') ?: $this->dns;
            }
            if (empty($data['interface']['MTU'])) {
                $data['interface']['MTU'] = ($pac[$key . 'mtu'] ?? '') ?: $this->mtu;
            }
        }
        foreach ($data['interface'] as $k => $v) {
            $conf[] = "$k = $v";
        }
        $ports = $this->getPorts();
        if (!empty($data['peers'])) {
            foreach ($data['peers'] as $peer) {
                $conf[] = '';
                $conf[] = !empty($peer['# PublicKey']) ? '# [Peer]' : '[Peer]';
                if (!empty($peer['Endpoint'])) {
                    $peer['Endpoint'] = (!empty($pac[$key . 'endpoint']) ? $this->ip : $this->getDomain()) . ":" . $ports[$this->wgName($instance)]['port'];
                }
                foreach ($peer as $k => $v) {
                    $conf[] = "$k = $v";
                }
            }
        }
        return implode(PHP_EOL, $conf);
    }

    public function presharedKey(?int $instance = null)
    {
        $key = $this->wgKey($instance) . 'presharedkey';
        $c   = $this->getPacConf();
        if (empty($c[$key])) {
            $psk = trim($this->dockerExecOut("{$this->getWGType(0, $instance)} genpsk", $this->wgName($instance)));
            $this->patchPacConf([$key => $psk]);
            return $psk;
        }
        return $c[$key];
    }

    // версия obf-конфига amnezia: 1 / 2 / 3.1 (ядро awg одно, версия задаёт набор полей конфига)
    public function amneziaVer(?int $instance = null)
    {
        $c   = $this->getPacConf();
        $key = $this->wgKey($instance) . 'amnezia_ver';
        if (!empty($c[$key])) {
            return (string) $c[$key];
        }
        $ak = (array) ($c[$this->wgKey($instance) . 'amnezia_keys'] ?? []);
        return array_key_exists('I1', $ak) ? '2' : '1';
    }

    // какие поля конфига выводить для версии
    public function amneziaFields($ver)
    {
        $base = ['Jc', 'Jmin', 'Jmax', 'S1', 'S2'];
        $h    = ['H1', 'H2', 'H3', 'H4'];
        if ($ver === '1') {
            return array_merge($base, $h);
        }
        if ($ver === '2') {
            return array_merge($base, $h, ['S3', 'S4', 'I1']);
        }
        return array_merge($base, $h, ['S3', 'S4', 'I1',
            'HeaderProtectionKey', 'ContentPaddingAddition',
            'RekeyAfterTime', 'RekeyTimeout', 'RejectAfterTime',
            'KeepaliveTimeout', 'MaxHandshakeAttempts',
            'RandomTrailers', 'DisableCookies']);
    }

    // все возможные поля (для очистки конфигов при смене версии)
    public function amneziaAllFields()
    {
        return $this->amneziaFields('3.1');
    }

    // AWG 1.x не понимает диапазоны в H1-H4
    public function amneziaFieldValue($field, $value, $ver)
    {
        if ($ver === '1' && in_array($field, ['H1', 'H2', 'H3', 'H4'], true) && strpos((string) $value, '-') !== false) {
            return explode('-', $value)[0];
        }
        return $value;
    }

    // набор obf-параметров для сторонних ядер (sing-box/mihomo): максимум awg 2.0
    public function amneziaCompatKeys($prefix = null)
    {
        $c   = $this->getPacConf();
        $ak  = (array) ($c[($prefix ?? $this->wgKey()) . 'amnezia_keys'] ?? []);
        $out = [];
        foreach ($this->amneziaFields('2') as $f) {
            if (isset($ak[$f]) && $ak[$f] !== '') {
                $out[$f] = $ak[$f];
            }
        }
        return $out;
    }

    // S1-S4 для AWG 3.1: header protection требует не меньше 12 байт
    public function genAmneziaPaddings()
    {
        for ($i = 0; $i < 100; $i++) {
            $s1 = random_int(15, 64);
            do {
                $s2 = random_int(15, 64);
            } while ($s1 + 56 === $s2 || $s1 === $s2);
            $s3    = random_int(12, 64);
            $s4    = random_int(12, 16);
            $sizes = [148 + $s1, 92 + $s2, 64 + $s3, 32 + $s4];
            if (count(array_unique($sizes)) === 4) {
                return ['S1' => $s1, 'S2' => $s2, 'S3' => $s3, 'S4' => $s4];
            }
        }
        return ['S1' => 20, 'S2' => 33, 'S3' => 24, 'S4' => 16];
    }

    public function genAmneziaKey(?int $instance = null)
    {
        $key = trim($this->dockerExecOut('awg genkey', $this->wgName($instance)));
        return $key ?: base64_encode(random_bytes(32));
    }

    // поддерживает ли установленный в контейнере awg-tools параметры 3.x
    public function awgToolsSupportsAwg3(?int $instance = null)
    {
        $out = trim($this->dockerExecOut('awg --version', $this->wgName($instance)));
        if (preg_match('~(\d+)\.(\d+)\.~', $out, $m)) {
            return (int) $m[1] >= 3;
        }
        return true; // версию узнать не удалось — не блокируем
    }

    public function amneziaKeys($ver = null, ?int $instance = null, bool $create = true)
    {
        $ver = $ver ?: $this->amneziaVer($instance);
        $c   = $this->getPacConf();
        $key = $this->wgKey($instance) . 'amnezia_keys';
        $ak  = (array) ($c[$key] ?? []);
        if (empty($ak) && !$create) {
            // режим только для чтения (рендер меню): не генерируем и не пишем в pac
            return [];
        }
        if (empty($ak)) {
            // S1 and S2: 15–64 bytes; constraints: S1 + 56 ≠ S2 and S1 ≠ S2
            $s1 = random_int(15, 64);
            do {
                $s2 = random_int(15, 64);
            } while ($s1 + 56 === $s2 || $s1 === $s2);

            // H1–H4: non-overlapping ranges in AWG 2.0 "MIN-MAX" format
            // 4 strict quarters inside signed int32 space to support all platforms
            $segments = [
                [0x01000000, 0x1FFFFFFF],
                [0x20000000, 0x3FFFFFFF],
                [0x40000000, 0x5FFFFFFF],
                [0x60000000, 0x7FFFFFFF],
            ];
            shuffle($segments);

            $h = [];
            foreach ($segments as [$seg_min, $seg_max]) {
                // Unique range width per header increases entropy
                $range_width = random_int(5_000_000, 50_000_000);
                $start = random_int($seg_min, $seg_max - $range_width);
                $h[] = $start . '-' . ($start + $range_width);
            }

            $ak = [
                'Jc'   => random_int(3, 7), // 10 is sometimes overkill, 3-7 is ideal
                'Jmin' => random_int(32, 64),
                'Jmax' => random_int(512, 1024),
                'S1'   => $s1,
                'S2'   => $s2,
                'S3'   => random_int(10, 64), // Avoid 0 to keep cookies obfuscated
                'S4'   => random_int(3, 16),  // 3-16 bytes is enough for data, saves MTU/traffic
                'H1'   => $h[0],
                'H2'   => $h[1],
                'H3'   => $h[2],
                'H4'   => $h[3],
                // Excellent custom signature (Yandex/Kinopoisk simulation)
                'I1'   => '<b 0x084481800001000300000000077469636b65747306776964676574096b696e6f706f69736b0272750000010001c00c0005000100000039001806776964676574077469636b6574730679616e646578c025c0390005000100000039002b1765787465726e616c2d7469636b6574732d776964676574066166697368610679616e646578036e657400c05d000100010000001c000457fafe25>',
            ];
        }

        // S3/S4 появились в 1.5, но в старых конфигах их может не быть
        if (in_array($ver, ['2', '3.1'], true)) {
            if (empty($ak['S3'])) {
                $ak['S3'] = random_int(10, 64);
            }
            if (empty($ak['S4'])) {
                $ak['S4'] = random_int(3, 16);
            }
        }

        // 3.0/3.1: header protection требует S1-S4 >= 12, иначе ядро не поднимет интерфейс
        if ($ver === '3.1') {
            if (empty($ak['HeaderProtectionKey'])) {
                $ak['HeaderProtectionKey'] = $this->genAmneziaKey($instance);
            }
            // ranged H1-H4 + RandomTrailers ломает классификатор пакетов в awg 3.x
            // (handshake/транспорт не распознаются), поэтому для 3.1 только фиксированные H
            $used = [];
            foreach (['H1', 'H2', 'H3', 'H4'] as $f) {
                $cur   = (string) ($ak[$f] ?? '');
                $fixed = strpos($cur, '-') === false ? $cur : '';
                if ($fixed === '' || in_array($fixed, $used, true)) {
                    do {
                        $fixed = (string) random_int(0x01000000, 0x7FFFFFFF);
                    } while (in_array($fixed, $used, true));
                    $ak[$f] = $fixed;
                }
                $used[] = $fixed;
            }
            $need = false;
            foreach (['S1', 'S2', 'S3', 'S4'] as $f) {
                if (empty($ak[$f]) || (int) $ak[$f] < 12) {
                    $need = true;
                }
            }
            if ($need) {
                $ak = array_merge($ak, $this->genAmneziaPaddings());
            }
            $ak += [
                'ContentPaddingAddition' => '10-100',
                'RekeyAfterTime'         => '100-120',
                'RekeyTimeout'           => '3-7',
                'RejectAfterTime'        => '150-180',
                'KeepaliveTimeout'       => '5-15',
                'MaxHandshakeAttempts'   => '15-20',
                'RandomTrailers'         => 'on',
                'DisableCookies'         => 'on',
            ];
        }

        // итоговые размеры сообщений не должны совпадать, иначе клиент считает конфиг битым
        if ($create && in_array($ver, ['2', '3.1'], true) && !empty($ak['S3']) && !empty($ak['S4'])) {
            for ($i = 0; $i < 20; $i++) {
                $sizes = [148 + (int) $ak['S1'], 92 + (int) $ak['S2'], 64 + (int) $ak['S3'], 32 + (int) $ak['S4']];
                if (count(array_unique($sizes)) === 4 && (int) $ak['S1'] + 56 !== (int) $ak['S2']) {
                    break;
                }
                $ak['S3'] = $ver === '3.1' ? random_int(12, 64) : random_int(10, 64);
            }
        }

        if ($create && $ak !== (array) ($c[$key] ?? [])) {
            $this->patchPacConf([$key => $ak]);
        }

        $out = [];
        foreach ($this->amneziaFields($ver) as $f) {
            if (isset($ak[$f]) && $ak[$f] !== '') {
                $out[$f] = $this->amneziaFieldValue($f, $ak[$f], $ver);
            }
        }
        return $out;
    }

    public function createPeer($ips_user = false, $name = false)
    {
        $instance  = $this->wgInstance();
        $am        = !empty($this->getPacConf()[$this->wgKey($instance) . 'amnezia']);
        $conf      = $this->readConfig($instance);
        if (empty($conf['interface']['Address'])) {
            $this->send($this->input['chat'], 'can not read wg0.conf from ' . $this->wgName($instance), $this->input['message_id']);
            return;
        }
        $ipnet     = explode('/', $conf['interface']['Address']);
        $server_ip = ip2long($ipnet[0]);
        $ips       = [$server_ip];
        $bitmask   = $ipnet[1];
        if (!empty($conf['peers'])) {
            foreach ($conf['peers'] as $k => $v) {
                $ips[] = ip2long(explode('/', $v['AllowedIPs'] ?: $v['# AllowedIPs'])[0]);
            }
        }
        $ip_count = (1 << (32 - $bitmask)) - count($ips) - 1;
        for ($i = 1; $i < $ip_count; $i++) {
            $ip = $i + $server_ip;
            if (!in_array($ip, $ips)) {
                $client_ip = long2ip($ip);
                break;
            }
        }
        $public_server_key = trim($this->dockerExecOut("echo {$conf['interface']['PrivateKey']} | {$this->getWGType(0, $instance)} pubkey", $this->wgName($instance)));
        $private_peer_key  = trim($this->dockerExecOut("{$this->getWGType(0, $instance)} genkey", $this->wgName($instance)));
        $public_peer_key   = trim($this->dockerExecOut("echo $private_peer_key | {$this->getWGType(0, $instance)} pubkey", $this->wgName($instance)));

        $name = ($name ? "$name" : '') . time();

        $conf['peers'][] = array_merge([
                '## name'    => $name,
                'PublicKey'  => $public_peer_key,
                'AllowedIPs' => "$client_ip/32",
            ],
            $am ? ['PresharedKey' => $this->presharedKey($instance)] : []
        );
        $client_conf = [
            'interface' => array_merge(
                [
                    '## name'    => $name,
                    'PrivateKey' => $private_peer_key,
                    'Address'    => "$client_ip/32",
                ],
                $am ? $this->amneziaKeys(null, $instance) : []
            ),
            'peers' => [
                    array_merge(
                        [
                            'PublicKey'           => $public_server_key,
                            'AllowedIPs'          => $ips_user ?: "0.0.0.0/0",
                            'PersistentKeepalive' => 20,
                        ],
                        $am ? ['PresharedKey' => $this->presharedKey($instance)] : []
                    ),
                ],
        ];
        $k = $this->saveClient($client_conf, $instance);
        $this->restartWG($this->createConfig($conf, $instance), false, $instance);
        $this->menu('client', "{$k}_-2");
    }

    public function deleteClient(int $client, ?int $instance = null)
    {
        $clients = $this->readClients($instance);
        unset($clients[$client]);
        $this->saveClients(array_values($clients), $instance);
    }

    public function saveClient(array $client, ?int $instance = null)
    {
        $r = array_merge($this->readClients($instance), [$client]);
        $this->saveClients($r, $instance);
        return count($r) - 1;
    }

    public function syncPortClients()
    {
        for ($i = 0; $i < 2; $i++) {
            $this->saveClients($this->readClients($i), $i);
        }
    }

    public function saveClients(array $clients, ?int $instance = null)
    {
        $c      = $this->getPacConf();
        $ports  = $this->getPorts();
        $name   = $this->wgName($instance);
        $domain = (($c['domain'] ?? '') ?: $this->ip) . ":" . $ports[$name]['port'];
        foreach ($clients as $k => $v) {
            $clients[$k]['peers'][0]['Endpoint'] = $domain;
        }
        $file = $this->wgInstance($instance) ? $this->clients1 : $this->clients;
        file_put_contents($file, json_encode($clients, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function getWGType($revert = 0, ?int $instance = null)
    {
        $wg = !empty($this->getPacConf()[$this->wgKey($instance) . 'amnezia']);
        return ($revert ? !$wg : $wg) ? 'awg' : 'wg';
    }

    public function restartWG($conf_str, $switch = false, ?int $instance = null)
    {
        $wg = $this->wgName($instance);
        // защита от затирания рабочего конфига пустым/битым результатом createConfig()
        if (!preg_match('~^\s*\[Interface\]~m', (string) $conf_str) || !preg_match('~^\s*PrivateKey\s*=\s*\S+~m', (string) $conf_str)) {
            $err = "refuse to write broken wg0.conf (no [Interface]/PrivateKey) to {$wg}";
            $this->dockerExecError($wg, 'restartWG', $err);
            if (!empty($this->input['chat'])) {
                $this->send($this->input['chat'], $err);
            }
            return false;
        }
        $this->dockerExec("echo '$conf_str' > /etc/wireguard/wg0.conf", $wg);
        $this->dockerExec("{$this->getWGType((int) $switch, $instance)}-quick down wg0", $wg);
        $r = $this->dockerExec("{$this->getWGType(0, $instance)}-quick up wg0", $wg);
        if (empty($r['ok'])) {
            $err = trim(($r['err'] ?? '') . PHP_EOL . ($r['out'] ?? ''));
            $this->dockerExec('printf %s ' . escapeshellarg($err) . ' > /tmp/wg_last_error', $wg);
            if (!empty($this->input['chat'])) {
                $this->send($this->input['chat'], "wg0 restart error:\n" . mb_substr($err, 0, 1500));
            }
        } else {
            $this->dockerExec('rm -f /tmp/wg_last_error', $wg);
        }
        return true;
    }

    public function autoupdate()
    {
        $p = $this->getPacConf();
        $p['autoupdate'] = !$p['autoupdate'];
        $this->setPacConf($p);
        $this->menu('config');
    }

    public function disconnect(...$args)
    {
        $this->send($this->input['chat'], "disconnect: \n" . var_export($args, true) . "\n", $this->input['message_id']);
    }

    // выполнение команды в контейнере через Docker API: ['out' => stdout, 'err' => stderr, 'code' => exit code, 'ok' => code === 0]
    // если нужен только текст вывода — используйте dockerExecOut()
    public function dockerExec($cmd, $service = 'wg', $wait = true)
    {
        $data = [
            'out'  => '',
            'err'  => '',
            'code' => null,
            'ok'   => false,
        ];

        try {
            $sock = '/var/run/docker.sock';

            if (!file_exists($sock)) {
                throw new Exception('docker socket not found');
            }

            $http = function ($url, $method = 'GET', $payload = null) use ($sock) {
                $ch = curl_init();
                $opts = [
                    CURLOPT_URL              => "http://localhost{$url}",
                    CURLOPT_CUSTOMREQUEST    => $method,
                    CURLOPT_RETURNTRANSFER   => true,
                    CURLOPT_UNIX_SOCKET_PATH => $sock,
                    CURLOPT_CONNECTTIMEOUT   => 10,
                    CURLOPT_TIMEOUT          => 3600,
                ];
                if (!is_null($payload)) {
                    $opts[CURLOPT_POSTFIELDS] = is_string($payload) ? $payload : json_encode($payload);
                    $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
                }
                curl_setopt_array($ch, $opts);
                $res = curl_exec($ch);
                $err = curl_error($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

                if ($res === false) {
                    throw new Exception("docker api error: {$err}");
                }
                if ($code >= 400) {
                    throw new Exception("docker api http {$code}: {$url}");
                }

                return (string) $res;
            };

            $containerId = $this->getContainerId($service, $http);
            $runCmd      = $cmd;

            if (!$wait) {
                // detached exec: процесс живёт без нас, вывод уходит в stdout контейнера
                // (fd 1 процесса pid 1) — оттуда его забирает Vector в Loki
                $runCmd .= ' >>/proc/1/fd/1 2>&1';
            }

            $exec = json_decode($http("/containers/{$containerId}/exec", 'POST', [
                'AttachStdin'  => false,
                'AttachStdout' => true,
                'AttachStderr' => true,
                'Tty'          => false,
                'Cmd'          => ['sh', '-c', $runCmd],
            ]), true) ?: [];

            if (empty($exec['Id'])) {
                throw new Exception("docker exec create fail for {$service}");
            }

            $raw = $http("/exec/{$exec['Id']}/start", 'POST', [
                'Detach' => !$wait,
                'Tty'    => false,
            ]);

            if ($wait) {
                // Docker stream format: 8 байт заголовка (1 байт типа, 3 байта паддинга, 4 байта длины BE) + данные
                $offset = 0;
                $len    = strlen($raw);
                while ($offset + 8 <= $len) {
                    $type   = ord($raw[$offset]);
                    $size   = unpack('N', substr($raw, $offset + 4, 4))[1];
                    $chunk  = substr($raw, $offset + 8, $size);
                    $offset += 8 + $size;

                    if ($type === 2) {
                        $data['err'] .= $chunk;
                    } else {
                        $data['out'] .= $chunk;
                    }
                }
            }

            $inspect      = json_decode($http("/exec/{$exec['Id']}/json"), true) ?: [];
            $data['code'] = empty($inspect['Running']) ? ($inspect['ExitCode'] ?? null) : null;
            $data['ok']   = $data['code'] === 0;
        } catch (Exception | Error $e) {
            $this->containers = []; // контейнер мог быть пересоздан — перечитаем id в следующий раз
            $data['err']      = $e->getMessage(); // чтобы вызывающий код мог показать причину
            $this->dockerExecError($service, $cmd, $e->getMessage());
        }

        return $data;
    }

    // то же самое, но возвращает только stdout — для мест, где нужен текст команды
    public function dockerExecOut($cmd, $service = 'wg', $wait = true)
    {
        return $this->dockerExec($cmd, $service, $wait)['out'];
    }

    // тихая проверка состояния сервиса: в отличие от dockerExec не пишет в лог ошибок,
    // когда контейнер остановлен (нужна для статусов в меню)
    public function serviceRunning($service, $force = false)
    {
        if (!$force && !empty($this->containers[$service][1]) && $this->containers[$service][1] >= time()) {
            return true;
        }
        if ($force) {
            // сбрасываем кеш контейнера: статус должен отражать текущее состояние, а не минутной давности
            unset($this->containers[$service]);
        }
        $sock = '/var/run/docker.sock';
        if (!file_exists($sock)) {
            return false;
        }
        $http = function ($url) use ($sock) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL              => "http://localhost{$url}",
                CURLOPT_RETURNTRANSFER   => true,
                CURLOPT_UNIX_SOCKET_PATH => $sock,
                CURLOPT_CONNECTTIMEOUT   => 5,
                CURLOPT_TIMEOUT          => 10,
            ]);
            $res  = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($res === false || $code >= 400) {
                throw new Exception("docker api {$code}");
            }
            return (string) $res;
        };
        try {
            $this->getContainerId($service, $http);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public function getContainerId($service, callable $http)
    {
        if (empty($this->containers[$service][1]) || $this->containers[$service][1] < time()) {
            $filters = rawurlencode(json_encode(['label' => ["com.docker.compose.service={$service}"]]));
            $workdir = getenv('COMPOSE_WORKDIR');

            // приоритет контейнеру своего compose-проекта, иначе берем первый найденный
            $find = function ($containers) use ($workdir) {
                $found = null;
                foreach ($containers ?: [] as $container) {
                    if (empty($container['Id'])) {
                        continue;
                    }
                    if (!empty($workdir) && ($container['Labels']['com.docker.compose.project.working_dir'] ?? '') === $workdir) {
                        return $container;
                    }
                    $found = $found ?: $container;
                }
                return $found;
            };

            // /containers/json без all=1 отдает только запущенные контейнеры
            $container = $find(json_decode($http("/containers/json?filters={$filters}"), true));

            if (empty($container)) {
                // контейнер может существовать, но быть остановленным — сообщаем реальное состояние, а не «not found»
                $stopped = $find(json_decode($http("/containers/json?all=1&filters={$filters}"), true));

                if (!empty($stopped)) {
                    $state = $stopped['State'] ?? 'unknown';

                    throw new Exception("container is not running for service: {$service} (state: {$state}, status: " . ($stopped['Status'] ?? 'unknown') . ')');
                }

                throw new Exception("container not found for service: {$service}" . ($workdir ? " (workdir: {$workdir})" : ''));
            }

            $this->containers[$service] = [$container['Id'], time() + 60];
        }

        return $this->containers[$service][0];
    }

    public function dockerExecError($service, $cmd, $message)
    {
        $message = '[' . date('Y-m-d H:i:s') . "] {$service}: {$message}\ncmd: {$cmd}";
        // ошибки docker exec идут в stderr процесса (docker -> Vector -> Loki)
        error_log($message);
        if (!empty($GLOBALS['debug']) && !empty($this->input['chat'])) {
            $this->send($this->input['chat'], $message, $this->input['message_id']);
        }
    }

    public function request($method, $data, $json_header = 0, $options = [])
    {
        // без таймаутов curl ждет ответ api.telegram.org бесконечно и процесс виснет
        $opt = [
            CURLOPT_URL             => $this->api . $method,
            CURLOPT_CUSTOMREQUEST   => 'POST',
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_POSTFIELDS      => $data,
            CURLOPT_CONNECTTIMEOUT  => 10,
            CURLOPT_TIMEOUT         => 30,
            CURLOPT_LOW_SPEED_LIMIT => 10,
            CURLOPT_LOW_SPEED_TIME  => 30,
            CURLOPT_NOSIGNAL        => true,
        ];

        $size = 0;
        foreach (is_array($data) ? $data : [] as $v) {
            if ($v instanceof CURLFile && is_file($v->getFilename())) {
                $size += (int) filesize($v->getFilename());
            }
        }

        $headers = [];
        if ($json_header) {
            $headers[] = 'Content-Type: application/json';
        }

        if ($size > 0) {
            // загрузка файла: 60 секунд + 10 секунд на каждый мегабайт
            $opt[CURLOPT_TIMEOUT] = 60 + (int) ceil($size / 1048576) * 10;
            // отключаем 100-continue, иначе каждая загрузка ждет лишнюю секунду
            $headers[] = 'Expect:';
        }

        // long polling: клиент должен ждать дольше, чем сервер держит запрос
        if ($method == 'getUpdates' && is_array($data) && !empty($data['timeout'])) {
            $opt[CURLOPT_TIMEOUT] = max($opt[CURLOPT_TIMEOUT], (int) $data['timeout'] + 15);
        }

        $opt[CURLOPT_HTTPHEADER] = $headers;

        $ch = curl_init();
        curl_setopt_array($ch, array_replace($opt, $options));
        $res  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($res === false) {
            $this->requestError($method, $data, $err ?: "curl failed, http code: $code");
            return null;
        }

        $r = json_decode($res, true);
        if (!empty($r['description'])) {
            $this->requestError($method, $data, $r['description'], $res);
        }
        return $r;
    }

    public function requestError($method, $data, $message, $response = null)
    {
        // ошибки api телеграма идут в stderr процесса (docker -> Vector -> Loki),
        // файла /logs/requests_error больше нет
        error_log('telegram request error: ' . $method . ': ' . $message . ' ' . json_encode([
            'request'  => $data,
            'response' => $response,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function polling()
    {
        // стартуем сразу после последнего известного апдейта: накопившийся за простой
        // бэклог не проигрываем (см. pollStartOffset)
        $offset  = $this->pollStartOffset();
        $delay   = 0;
        $lastErr = '';
        // процесс поллинга считается живым сразу: healthcheck контейнера php смотрит на /start,
        // иначе при недоступном api (нет сети/DNS до telegram, неверный TELEGRAM_API) файла нет
        // никогда, php навсегда unhealthy и зависящий от него ng не поднимается вообще
        file_put_contents('/start', 1);
        while (true) {
            if ($delay > 0) {
                sleep($delay);
            }
            $r = $this->request('getUpdates', [
                'offset'  => $offset,
                'limit'   => 3,
                'timeout' => 5,
            ]);
            if (is_null($r)) {
                // сеть/таймаут: не дергаем api сразу, но и не долбим его вечно раз в 3 секунды
                $delay = min(30, max(3, $delay * 2));
                continue;
            }
            $err = (string) ($r['description'] ?? '');
            if ($err !== '') {
                $delay = 3;
                // 409 = висит вебхук или getUpdates уже держит другой процесс (второй поллер).
                // Сами снимаем вебхук и повторяем — иначе бот молча спит в этом цикле вечно
                if (stripos($err, 'Conflict') !== false || stripos($err, 'terminated by other getUpdates') !== false) {
                    $this->request('deleteWebhook', []);
                    $delay = 1;
                } elseif (stripos($err, 'Unauthorized') !== false || stripos($err, 'Not Found') !== false) {
                    // неверный/отозванный токен: частые запросы бессмысленны, только шум в логах
                    $delay = 60;
                }
                if ($lastErr !== $err) {
                    $lastErr = $err;
                    error_log('getUpdates: ' . $err);
                }
                continue;
            }
            $lastErr = '';
            $delay   = 0;
            file_put_contents('/start', 1);
            if (!empty($r['result'])) {
                foreach ($r['result'] as $v) {
                    try {
                        $this->input($v);
                    } catch (Throwable $e) {
                        error_log($e);
                    } finally {
                        session_write_close();
                    }
                    $offset = max($offset, $v['update_id']);
                }
                $offset++;
            } else {
                // апдейтов нет — это норма, просто ждём следующий long-poll
                $delay = 1;
            }
        }
    }

    // offset для старта поллинга = последний update_id + 1. Так бэклог, нажатый пока бот
    // лежал, не проигрывается: иначе апдейты идут по 3 за итерацию, а каждый может дёргать
    // docker exec (пересоздание контейнера, рестарт сервиса) — новые нажатия ждут в очереди.
    // Пустая очередь (или api недоступен) → -1: отдаём всё новое, что придёт.
    protected function pollStartOffset(): int
    {
        $r    = $this->request('getUpdates', ['offset' => -1, 'limit' => 1, 'timeout' => 0]);
        $last = 0;
        foreach ((array) ($r['result'] ?? []) as $v) {
            $last = max($last, (int) ($v['update_id'] ?? 0));
        }
        return $last > 0 ? $last + 1 : -1;
    }

    public function setcommands()
    {
        $data = [
            'commands' => [
                [
                    'command'     => 'menu',
                    'description' => '...',
                ],
                [
                    'command'     => 'id',
                    'description' => 'your id telegram',
                ],
            ]
        ];
        $this->request('setMyCommands', json_encode($data), 1);
    }

    public function send($chat, $text, ?int $to = 0, $button = false, $reply = false, $mode = 'HTML', $disable_notification = false)
    {
        if (is_null($text)) {
            $text = '';
        }
        if ($button) {
            $extra = ['inline_keyboard' => $button];
        }
        if (false !== $reply) {
            $extra = [
                'force_reply'             => true,
                'input_field_placeholder' => $reply,
                'selective'               => true,
            ];
        }
        $length = 3096;
        if (mb_strlen($text, 'utf-8') > $length) {
            $tails = $this->splitText($text, $length);
            foreach ($tails as $k => $v) {
                $data = [
                    'chat_id'                  => $chat,
                    'text'                     => "$v\n",
                    'parse_mode'               => $mode,
                    // 'disable_web_page_preview' => true,
                    'disable_notification'     => $disable_notification,
                    'reply_to_message_id'      => 0 == $k && $to > 0 ? $to : false,
                ];
                if ($k == array_key_last($tails)) {
                    if ($extra) {
                        $data['reply_markup'] = json_encode($extra);
                    }
                }
                $r = $this->request('sendMessage', $data);
            }
        } else {
            $data = [
                'chat_id'                  => $chat,
                'text'                     => $text,
                'parse_mode'               => $mode,
                // 'disable_web_page_preview' => true,
                'disable_notification'     => $disable_notification,
                'reply_to_message_id'      => $to,
            ];
            if (!empty($extra)) {
                $data['reply_markup'] = json_encode($extra);
            }
            $r = $this->request('sendMessage', $data);
        }
        return $r;
    }

    public function splitText($text, $size = 4096)
    {
        // куски собираем накопителем и следим за длиной: раньше индекс куска считался как
        // ceil(кумулятивная_длина / size), поэтому сообщение могло выйти длиннее лимита
        // телеграма (4096) и отклонялось целиком — часть текста терялась
        $size = max(1, (int) $size);
        $out  = [];
        $cur  = '';
        foreach (preg_split('~\n~', (string) $text) as $line) {
            if ($cur !== '' && mb_strlen($cur, 'utf-8') + mb_strlen($line, 'utf-8') + 1 > $size) {
                $out[] = $cur;
                $cur   = '';
            }
            $cur .= $line . "\n";
        }
        if ($cur !== '') {
            $out[] = $cur;
        }
        return $out ?: [(string) $text];
    }

    public function sendDraft($chat, $draft_id, $text = '', $mode = 'HTML')
    {
        $data = [
            'chat_id'    => $chat,
            'draft_id'   => $draft_id,
            'text'       => $text,
            'parse_mode' => $mode,
        ];
        return $this->request('sendMessageDraft', json_encode($data), 1);
    }

    public function image($chat, $id_url_cFile, $caption = false, $to = false)
    {
        return $this->request('sendPhoto', [
            'chat_id'             => $chat,
            'photo'               => $id_url_cFile,
            'caption'             => $caption,
            'reply_to_message_id' => $to,
        ]);
    }

    public function sendPhoto($chat, $id_url_cFile, $caption = false, $to = false)
    {
        return $this->request('sendPhoto', [
            'chat_id'             => $chat,
            'photo'               => $id_url_cFile,
            'caption'             => $caption,
            'reply_to_message_id' => $to,
            'parse_mode'          => 'html',
        ]);
    }

    public function sendFile($chat, $id_url_cFile, $caption = false, $to = false)
    {
        return $this->request('sendDocument', [
            'chat_id'             => $chat,
            'document'            => $id_url_cFile,
            'caption'             => $caption,
            'reply_to_message_id' => $to,
            'parse_mode'          => 'html',
        ]);
    }

    public function update($chat, $message_id, $text, $button = false, $reply = false, $mode = 'HTML')
    {
        if ($button) {
            $extra = ['inline_keyboard' => $button];
        }
        if ($reply !== false) {
            $extra = [
                'force_reply'             => true,
                'input_field_placeholder' => $reply
            ];
        }
        $data = [
            'chat_id'                  => $chat,
            'message_id'               => $message_id,
            'text'                     => $text,
            'parse_mode'               => $mode,
            'disable_web_page_preview' => true,
        ];
        if (!empty($extra)) {
            $data['reply_markup'] = json_encode($extra);
        }
        return $this->request('editMessageText', $data);
    }

    // HTML-виджет (Bot API 10.4): html фиксируется в сообщении, состояние меняется только
    // через editWidgetData() -> chat_data. Лимиты: html <= 32768 байт (<= 4096 после zlib),
    // caption/chat_data <= 1024 байт, widgets пока работают только в приватном чате с ботом
    public function sendWidget($chat, $html, $caption = '', $chat_data = '', $width = 0, $height = 0, $button = false)
    {
        $data = [
            'chat_id'    => $chat,
            'html'       => $html,
            'caption'    => $caption,
            'parse_mode' => 'HTML',
            'chat_data'  => $chat_data,
        ];
        if ($width > 0) {
            $data['width'] = (int) $width;
        }
        if ($height > 0) {
            $data['height'] = (int) $height;
        }
        if ($button) {
            $data['reply_markup'] = json_encode(['inline_keyboard' => $button]);
        }
        return $this->request('sendWidget', $data);
    }

    public function editWidgetData($chat, $message_id, $chat_data)
    {
        return $this->request('editMessageWidgetData', [
            'chat_id'    => $chat,
            'message_id' => $message_id,
            'chat_data'  => $chat_data,
        ]);
    }

    public function answer($callback_id, $textNotify = false, $notify = false)
    {
        return $this->request('answerCallbackQuery', [
            'callback_query_id' => $callback_id,
            'show_alert'        => $notify,
            'text'              => $textNotify,
        ]);
    }

    public function delete($chat, $message_id)
    {
        $data = [
            'chat_id'    => $chat,
            'message_id' => $message_id,
        ];
        return $this->request('deleteMessage', $data);
    }

    public function pin($chat, $message_id, $notnotify = true)
    {
        $data = [
            'chat_id'    => $chat,
            'message_id' => $message_id,
            'disable_notification' => $notnotify,
        ];
        return $this->request('pinChatMessage', $data);
    }

    public function unpin($chat, $message_id)
    {
        $data = [
            'chat_id'    => $chat,
            'message_id' => $message_id,
        ];
        return $this->request('unpinChatMessage', $data);
    }
}

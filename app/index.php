<?php

require __DIR__ . '/timezone.php';
require __DIR__ . '/config.php';
if ($c['debug']) {
    require __DIR__ . '/debug.php';
}
require __DIR__ . '/calc.php';
require __DIR__ . '/bot.php';
require __DIR__ . '/i18n.php';
if (file_exists(__DIR__ . '/override.php')) {
    include __DIR__ . '/override.php';
}
$bot  = new Bot($c['key'], $i);
$hash = $bot->getHashBot();
if (!empty($_GET['hash'])) {
    $t = $_GET;
    unset($t['hash']);
    ksort($t);
    foreach ($t as $k => $v) {
        $s[] = "$k=$v";
    }
    $s      = implode("\n", $s);
    $sk     = hash_hmac('sha256', $c['key'], "WebAppData", true);
    $webapp = hash_hmac('sha256', $s, $sk) == $_GET['hash'];
}

switch (true) {
    // tlgrm
    case 'POST' == $_SERVER['REQUEST_METHOD'] && preg_match('~^/tlgrm~', $_SERVER['REQUEST_URI']) && $_GET['k'] == $c['key']:
        $bot->input();
        break;

    // save template
    case preg_match('~^' . preg_quote("/webapp$hash/save") . '~', $_SERVER['REQUEST_URI']) && $webapp && !empty($_POST['json']):
        echo json_encode($bot->saveTemplate($_POST['name'], $_POST['type'], $_POST['json']));
        break;

    // cookie вебаппа (c=<хеш бота>): лончер зовёт check/logs для логов и check для adguard
    case preg_match('~^' . preg_quote("/webapp$hash/check") . '~', $_SERVER['REQUEST_URI']) && $webapp:
        setcookie('c', $hash, 0, '/');
        echo preg_match('~/check/logs(?:\?|$)~', $_SERVER['REQUEST_URI']) ? "/logs$hash/" : "/adguard$hash/";
        break;

    case preg_match('~^' . preg_quote("/pac$hash/sub") . '~', $_SERVER['REQUEST_URI']) && file_exists(__DIR__ . '/subscription.php'):
        $bot->sub();
        exit;

    // subs & pac
    case preg_match('~^' . preg_quote("/pac$hash") . '~', $_SERVER['REQUEST_URI']):
        if (!empty($t = unserialize(base64_decode(explode('/', $_SERVER['REQUEST_URI'])[2])))) { // fix sing-box import
            $_GET = array_merge($_GET, $t);
        }
        $type    = $_GET['t'] ?? 'pac';
        $address = $_GET['a'] ?: '127.0.0.1';
        $port    = $_GET['p'] ?: '1080';
        switch ($type) {
            case 's':
            case 'si':
            case 'cl':
                $bot->subscription();
                exit;

            case 'te':
                if (!empty($_GET['te'])) {
                    $t = $bot->getPacConf()["{$_GET['ty']}templates"][$_GET['te']];
                } else {
                    $t = json_decode(file_get_contents("/config/{$_GET['ty']}.json"), true);
                }
                if ($t) {
                    header('Content-Type: text/html');
                    $t = json_encode($t, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $name = $_GET['te'] ?: 'origin';
                    $type = $_GET['ty'];
                    echo <<<HTML
                        <!DOCTYPE HTML>
                        <html lang="en" style="height:100%">
                        <head>
                            <!-- when using the mode "code", it's important to specify charset utf-8 -->
                            <meta charset="utf-8">
                            <meta name="viewport" content="width=device-width, initial-scale=1.0">

                            <link href="/webapp$hash/jsoneditor.min.css" rel="stylesheet" type="text/css">
                            <script src="/webapp$hash/jsoneditor.min.js"></script>
                            <script src="/webapp$hash/jquery-3.7.1.min.js"></script>
                            <script src="https://telegram.org/js/telegram-web-app.js"></script>
                        </head>
                        <body style="height:100%">
                            <!-- Переключатель режимов: tree (по умолчанию, как было)
                                 и code — на телефоне дерево на 100 КБ конфига
                                 тяжело, а code рисует один текстовый редактор.
                                 Кнопки — обычные HTML над редактором: у JSONEditor
                                 своего переключателя нет. -->
                            <div id="modebar">
                                <button type="button" id="mode-tree" class="active">Tree</button>
                                <button type="button" id="mode-code">Code</button>
                            </div>
                            <div id="jsoneditor"></div>

                            <style>
                                html, body { height: 100%; margin: 0; }
                                body { display: flex; flex-direction: column; }
                                #modebar { flex: 0 0 auto; display: flex; gap: 6px; padding: 6px 8px;
                                           background: #f5f5f5; border-bottom: 1px solid #ddd; }
                                #modebar button { flex: 1; padding: 8px 0; border: 1px solid #ccc; border-radius: 6px;
                                                  background: #fff; font-size: 14px; }
                                #modebar button.active { background: #2a6df4; color: #fff; border-color: #2a6df4; }
                                #jsoneditor { flex: 1 1 auto; min-height: 0; }
                                /* На тач-экране hover нет: ручка drag крупнее (32px) и жест по ней
                                   не скроллит страницу (touch-action:none). В jsoneditor.min.css
                                   ручка видна всегда, кроме выделенной строки
                                   (tr.jsoneditor-selected button.jsoneditor-dragarea{visibility:hidden}),
                                   поэтому visibility:visible !important возвращает её и там. */
                                @media (pointer: coarse), (hover: none) {
                                    div.jsoneditor-tree button.jsoneditor-dragarea {
                                        visibility: visible !important;
                                        min-width: 32px;
                                        min-height: 32px;
                                        touch-action: none;
                                    }
                                }
                            </style>

                            <script>
                                jQuery(function($) {
                                    var tg = window.Telegram.WebApp;
                                    const container = document.getElementById("jsoneditor")
                                    // Режим помним между открытиями: на телефоне code
                                    // удобнее, и каждый раз переключаться незачем.
                                    let mode = 'tree';
                                    try { mode = localStorage.getItem('vpnbot_editor_mode') || 'tree'; } catch (e) {}
                                    if (mode !== 'code') mode = 'tree';
                                    let editor;
                                    const saveText = '{$bot->i18n('save')}';
                                    const invalidText = '{$bot->i18n('invalid json')}';
                                    // В code-режиме onChange срабатывает на каждый символ, а
                                    // разбор всего текста (до 100 КБ) и setText кнопки — это
                                    // вызов моста Telegram. Поэтому: обновляем кнопку с
                                    // задержкой и только когда состояние реально сменилось.
                                    let saveTimer = null;
                                    let saveState = '';
                                    function updateSaveButton() {
                                        if (!editor) return;
                                        let ok = true;
                                        try { JSON.parse(editor.getText()); } catch (err) { ok = false; }
                                        if (ok === saveState) return;
                                        saveState = ok;
                                        tg.MainButton.setText(ok ? saveText : invalidText);
                                        // с битым JSON сохранять нечего — кнопка выключена,
                                        // запрос на сервер не уйдёт
                                        if (ok) {
                                            tg.MainButton.enable();
                                        } else {
                                            tg.MainButton.disable();
                                        }
                                    }
                                    function scheduleSaveButton() {
                                        clearTimeout(saveTimer);
                                        saveTimer = setTimeout(updateSaveButton, 200);
                                    }
                                    const options = { mode: mode, onChange: scheduleSaveButton }
                                    editor = new JSONEditor(container, options)
                                    editor.set({$t});

                                    // Touch-drag в tree-режиме: JSONEditor слушает
                                    // mousedown/mousemove/mouseup, а на телефоне
                                    // touch-событий у него нет. Переводим касание
                                    // ручки .jsoneditor-dragarea в синтетические
                                    // mouse-события — библиотека сама двигает узел.
                                    // Всё это держим в IIFE, чтобы drag/touchOf/mouseEvt
                                    // не попадали в общую область видимости обработчика.
                                    ;(function () {
                                        let drag = null;
                                        function touchOf(list, id) {
                                            for (let i = 0; i < list.length; i++) {
                                                if (list[i].identifier === id) return list[i];
                                            }
                                            return list[0] || null;
                                        }
                                        function mouseEvt(type, x, y) {
                                            const ev = new MouseEvent(type, {
                                                bubbles: true,
                                                cancelable: true,
                                                view: window,
                                                clientX: x,
                                                clientY: y,
                                                button: 0,
                                                buttons: type === 'mouseup' ? 0 : 1
                                            });
                                            try {
                                                Object.defineProperty(ev, 'pageX', { get: function () { return x + window.scrollX; } });
                                                Object.defineProperty(ev, 'pageY', { get: function () { return y + window.scrollY; } });
                                            } catch (err) {}
                                            return ev;
                                        }
                                        container.addEventListener('touchstart', function (e) {
                                            if (drag || e.touches.length !== 1) return;
                                            const t = e.touches[0];
                                            const target = e.target;
                                            const handle = target && target.closest ? target.closest('.jsoneditor-dragarea') : null;
                                            if (!handle) return;
                                            e.preventDefault();
                                            drag = {
                                                id: t.identifier,
                                                handle: handle,
                                                userSelect: document.body.style.userSelect,
                                                webkitUserSelect: document.body.style.webkitUserSelect
                                            };
                                            document.body.style.userSelect = 'none';
                                            document.body.style.webkitUserSelect = 'none';
                                            handle.dispatchEvent(mouseEvt('mousedown', t.clientX, t.clientY));
                                        }, { passive: false });
                                        container.addEventListener('touchmove', function (e) {
                                            if (!drag) return;
                                            const t = touchOf(e.touches, drag.id);
                                            if (!t) return;
                                            e.preventDefault();
                                            window.dispatchEvent(mouseEvt('mousemove', t.clientX, t.clientY));
                                        }, { passive: false });
                                        function dragEnd(e) {
                                            if (!drag) return;
                                            const old = drag;
                                            const t = touchOf(e.changedTouches, drag.id);
                                            if (!t) {
                                                drag = null;
                                                document.body.style.userSelect = old.userSelect;
                                                document.body.style.webkitUserSelect = old.webkitUserSelect;
                                                return;
                                            }
                                            e.preventDefault();
                                            drag = null;
                                            document.body.style.userSelect = old.userSelect;
                                            document.body.style.webkitUserSelect = old.webkitUserSelect;
                                            window.dispatchEvent(mouseEvt('mouseup', t.clientX, t.clientY));
                                        }
                                        container.addEventListener('touchend', dragEnd, { passive: false });
                                        container.addEventListener('touchcancel', dragEnd, { passive: false });
                                    })();
                                    function setMode(m) {
                                        if (editor.getMode() === m) {
                                            $('#mode-tree').toggleClass('active', m === 'tree');
                                            $('#mode-code').toggleClass('active', m === 'code');
                                            return;
                                        }
                                        // При переключении code -> tree JSONEditor сам
                                        // парсит текст: в code-режиме его get() делает
                                        // JSON.parse и бросает исключение на битом JSON.
                                        // Проверяем заранее, чтобы не уронить обработчик
                                        // и показать «некорректный JSON».
                                        if (m === 'tree') {
                                            try { JSON.parse(editor.getText()); }
                                            catch (err) {
                                                updateSaveButton();
                                                return;
                                            }
                                        }
                                        editor.setMode(m);
                                        try { localStorage.setItem('vpnbot_editor_mode', m); } catch (e) {}
                                        $('#mode-tree').toggleClass('active', m === 'tree');
                                        $('#mode-code').toggleClass('active', m === 'code');
                                        updateSaveButton();
                                    }
                                    $('#mode-tree').on('click', () => setMode('tree'));
                                    $('#mode-code').on('click', () => setMode('code'));
                                    setMode(mode);
                                    tg.MainButton.show().setText(saveText).onClick(function (e) {
                                        var self = this;
                                        $.ajax({
                                            url: '/webapp$hash/save?' + tg.initData,
                                            method: 'POST',
                                            data: {
                                                name: '$name',
                                                type: '$type',
                                                json: editor.getText()
                                            },
                                            dataType: 'json'
                                        }).done(function (r) {
                                            // ответ сервера перезаписывает подпись кнопки —
                                            // сбрасываем кэш, чтобы правка текста вернула
                                            // «сохранить»/«некорректный JSON»
                                            saveState = '';
                                            if (r.status == true) {
                                                tg.MainButton.setText('{$bot->i18n('success')}')
                                                setTimeout(() => {
                                                    tg.close();
                                                }, 500);
                                            } else {
                                                tg.MainButton.setText(r.message);
                                            }
                                        }).fail(function (r) {
                                            saveState = '';
                                            tg.MainButton.setText('{$bot->i18n('error')}')
                                        });
                                    });
                                });
                            </script>
                        </body>
                        </html>
                        HTML;
                    exit;
                }

            default:
                if (file_exists($file = __DIR__ . "/zapretlists/$type")) {
                    $pac = file_get_contents($file);
                    header('Content-Type: text/plain');
                    echo str_replace([
                        '~address~',
                        '~port~',
                    ], [
                        $address,
                        $port,
                    ], $pac);
                    exit;
                }
                break;
        }
        break;

    default:
        header('500', true, 500);
}

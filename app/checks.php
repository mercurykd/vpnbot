<?php

// консольная проверка доступности сервисов с этого VPS:
// docker compose exec -T php php checks.php   (или make checks)
// показывает, резолвятся/открываются ли youtube (сайт и CDN видео), gemini, openai,
// chatgpt, netflix, telegram, и в какой стране Cloudflare видит IP сервера.

ini_set('session.use_cookies', 0);

require __DIR__ . '/timezone.php';

require __DIR__ . '/bot.php';
require __DIR__ . '/config.php';
require __DIR__ . '/i18n.php';

$bot = new Bot($c['key'], $i);
echo $bot->checksConsole() . "\n";

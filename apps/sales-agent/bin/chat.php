<?php

declare(strict_types=1);

/*
 * Talk to the sales agent in a terminal, exactly as a website visitor would.
 *
 *   php bin/chat.php                      interactive; type "exit" to quit, "new" for a fresh chat
 *   php bin/chat.php "price for 12 salesmen?"   one message, then exit
 */

use SalesAgent\Agent\ConversationContext;

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

/** @var \SalesAgent\App $app */
$app = require __DIR__ . '/../src/bootstrap.php';

$newId = static fn (): string => 'cli_' . bin2hex(random_bytes(16));
$conversationId = $newId();
$ask = static function (string $text) use ($app, &$conversationId): void {
    $reply = $app->agent->reply(new ConversationContext($conversationId, 'cli'), $text);
    $tools = $reply->toolsUsed !== [] ? '  [tools: ' . implode(', ', $reply->toolsUsed) . ']' : '';
    echo "\n{$app->config->agentName}: {$reply->text}{$tools}\n\n";
};

if ($argc > 1) {
    $ask(implode(' ', array_slice($argv, 1)));
    exit(0);
}

echo "Chatting with {$app->config->agentName} (model {$app->config->model}). Type \"exit\" to quit, \"new\" to start over.\n\n";
while (true) {
    $line = readline('You: ');
    if ($line === false || trim($line) === 'exit') {
        break;
    }
    if (trim($line) === 'new') {
        $conversationId = $newId();
        echo "(new conversation)\n";
        continue;
    }
    if (trim($line) !== '') {
        readline_add_history($line);
        $ask($line);
    }
}

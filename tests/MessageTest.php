<?php

declare(strict_types=1);

use watchkeeperhq\watchkeeper\services\Message;

it('fills in each named placeholder and leaves the rest of the text alone', function() {
    $message = new Message('{name} holds {count} keys, not {other}.', ['name' => 'WK_KEY', 'count' => 2]);

    expect((string) $message)->toBe('WK_KEY holds 2 keys, not {other}.')
        ->and($message->text)->toBe('{name} holds {count} keys, not {other}.')
    ;
});

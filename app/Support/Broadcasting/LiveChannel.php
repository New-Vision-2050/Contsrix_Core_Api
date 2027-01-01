<?php

declare(strict_types=1);

namespace App\Support\Broadcasting;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;

/**
 * The channels of a live update. It goes out on a private one, which routes/channels.php opens to its user or company.
 *
 * A copy goes out under the same name without a sign-in, for clients that have not moved yet. The website has. Once the
 * mobile app listens to the private channels too, set BROADCAST_OPEN_COPIES=false.
 */
class LiveChannel
{
    /** @return list<Channel> */
    public static function for(string $name): array
    {
        return config('broadcasting.open_copies')
            ? [new PrivateChannel($name), new Channel($name)]
            : [new PrivateChannel($name)];
    }
}

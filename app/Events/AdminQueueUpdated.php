<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class AdminQueueUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public array $items;

    private readonly string $tenantId;

    public function __construct(array $items)
    {
        $this->items = $items;
        $this->tenantId = (string) tenant('id');
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('tenant.'.$this->tenantId.'.admin.queue'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'AdminQueueUpdated';
    }
}

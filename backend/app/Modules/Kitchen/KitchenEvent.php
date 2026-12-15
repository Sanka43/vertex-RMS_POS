<?php

namespace App\Modules\Kitchen;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * One class for the four realtime events (docs/m5-spec.md §5.4). Ids and statuses only, never prices.
 * Sent synchronously from an after-commit callback (see KitchenService::broadcast), so no queue worker
 * needs to know which tenant database to use.
 */
class KitchenEvent implements ShouldBroadcastNow
{
    public function __construct(public string $name, public string $tenantId, public string $branchId, public array $payload) {}

    public static function channelName(string $tenantId, string $branchId): string
    {
        return "tenant.{$tenantId}.branch.{$branchId}.kitchen";
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel(self::channelName($this->tenantId, $this->branchId))];
    }

    public function broadcastAs(): string
    {
        return $this->name;
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}

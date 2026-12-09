<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return tenancy()->initialized && (int) $user->id === (int) $id;
});

Broadcast::channel('tenant.{tenantId}.admin.queue', function ($user, string $tenantId) {
    return tenancy()->initialized && (string) tenant('id') === $tenantId && $user !== null;
});

<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('agents.{id}', function (User $user, $id) {
    return $user->agents()->where('id', $id)->exists();
});


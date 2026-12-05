<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Webhooks are retried with the same event id: remember the ones already handled. */
class ProcessedEvent extends Model
{
    protected $fillable = ['event_id'];
}

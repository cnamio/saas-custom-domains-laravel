<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A customer's own domain. pending: waiting for DNS · active: Cnamio confirmed every record · failed: 72 h without that.
 * health is the monitoring state after connection (domain.records_missing / domain.records_restored).
 */
class CustomDomain extends Model
{
    public const FORMAT = '/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    protected $fillable = ['domain', 'customer_id', 'status', 'job_id', 'health'];

    public static function normalize(mixed $value): ?string
    {
        $name = is_string($value) ? rtrim(strtolower(trim($value)), '.') : '';

        return preg_match(self::FORMAT, $name) ? $name : null;
    }

    public function toPageArray(): array
    {
        return ['domain' => $this->domain, 'status' => $this->status, 'health' => $this->health, 'jobId' => $this->job_id,
            'updatedAt' => $this->updated_at?->toIso8601String()];
    }
}

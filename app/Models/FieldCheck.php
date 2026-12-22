<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\FieldCheckOutcome;
use App\Enums\FieldCheckType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A check-in or check-out of an appointment, sent by the field app.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $appointment_id
 * @property int $professional_id
 * @property int|null $user_id
 * @property string $client_uuid
 * @property FieldCheckType $type
 * @property FieldCheckOutcome|null $outcome
 * @property string|null $note
 * @property Carbon $occurred_at
 * @property string|null $latitude
 * @property string|null $longitude
 * @property int|null $accuracy_meters
 * @property string|null $conflict
 * @property Carbon|null $created_at
 */
#[Fillable(['tenant_id', 'appointment_id', 'professional_id', 'user_id', 'client_uuid', 'type', 'outcome', 'note', 'occurred_at', 'latitude', 'longitude', 'accuracy_meters', 'conflict'])]
class FieldCheck extends Model
{
    use BelongsToTenant;

    /**
     * @return BelongsTo<Appointment, $this>
     */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function mapUrl(): ?string
    {
        return $this->latitude === null || $this->longitude === null
            ? null
            : 'https://www.google.com/maps/search/?api=1&query='.$this->latitude.','.$this->longitude;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => FieldCheckType::class,
            'outcome' => FieldCheckOutcome::class,
            'occurred_at' => 'datetime',
            'latitude' => 'decimal:6',
            'longitude' => 'decimal:6',
            'accuracy_meters' => 'integer',
        ];
    }
}

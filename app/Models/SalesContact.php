<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A contact sent through the commercial landing page. Platform record: it belongs to no company.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string|null $company_name
 * @property string $message
 * @property Carbon|null $crm_sent_at
 * @property string|null $crm_error
 * @property Carbon|null $created_at
 */
#[Fillable(['name', 'email', 'phone', 'company_name', 'message', 'crm_sent_at', 'crm_error'])]
class SalesContact extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['crm_sent_at' => 'datetime'];
    }
}

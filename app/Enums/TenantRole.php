<?php

namespace App\Enums;

enum TenantRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Operator = 'operator';

    /** Works on site: reaches only the field app (/campo), never the panel. See ResolveTenant. */
    case Field = 'field';

    /**
     * Roles that work in the panel, in any capacity.
     *
     * @return list<self>
     */
    public static function panel(): array
    {
        return [self::Owner, self::Admin, self::Operator];
    }

    /**
     * Whether an admin (not only an owner) may grant this role and manage who has it.
     */
    public function isManagedByAdmins(): bool
    {
        return $this === self::Operator || $this === self::Field;
    }
}

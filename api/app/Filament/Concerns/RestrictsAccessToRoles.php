<?php

namespace App\Filament\Concerns;

use App\Modules\Identity\Enums\Role;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Membatasi semua aksi resource Filament (lihat, buat, ubah, hapus) ke role tertentu.
 * Admin selalu boleh. Tanpa ini, Filament mengizinkan semua aksi untuk model tanpa Policy,
 * sehingga role pm/finance bisa, misalnya, mengubah role user lain.
 */
trait RestrictsAccessToRoles
{
    /**
     * Role selain admin yang boleh membuka resource ini.
     *
     * @return list<Role>
     */
    abstract protected static function allowedRoles(): array;

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $roles = array_map(fn (Role $role): string => $role->value, [Role::Admin, ...static::allowedRoles()]);

        if (! auth()->user()?->hasAnyRole($roles)) {
            return Response::deny();
        }

        return parent::getAuthorizationResponse($action, $record);
    }
}

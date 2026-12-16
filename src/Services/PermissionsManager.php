<?php

namespace Hubleto\Framework\Services;

use Hubleto\Framework\Core;
use Hubleto\Framework\Interfaces\PermissionsManagerInterface;
use Hubleto\Framework\Model;
use Hubleto\Framework\Exceptions\NotEnoughPermissionsException;

/**
 * Default manager for permissions before executing any controller.
 * *Note: Do not confuse with CRUD permissions implemented in model's getPermissions() method.*
 */
class PermissionsManager extends Core implements PermissionsManagerInterface
{

  protected bool $grantAllPermissions = false;
  protected array $permissionsData = [];
  public array $administratorRoles = [];
  public array $administratorTypes = [];

  protected string $permission = '';

  public function init(): void
  {
    $this->permissionsData = $this->loadPermissions();
    $this->expandPermissionGroups();
    $this->administratorRoles = $this->loadAdministratorRoles();
    $this->administratorTypes = $this->loadAdministratorTypes();
  }

  public function getPermission(): string
  {
    return $this->permission;
  }

  public function setPermission(string $permission): void
  {
    $this->permission = $permission;
  }

  public function createUserRoleModel(): Model
  {
    return $this->getModel(\Hubleto\Framework\Models\UserRole::class);
  }

  public function createRolePermissionModel(): Model
  {
    return $this->getModel(\Hubleto\Framework\Models\RolePermission::class);
  }

  public function DANGEROUS__grantAllPermissions(): void
  {
    $this->grantAllPermissions = true;
  }

  public function revokeGrantAllPermissions(): void
  {
    $this->grantAllPermissions = false;
  }

  public function loadAdministratorRoles(): array
  {
    return [];
  }

  public function loadAdministratorTypes(): array
  {
    return [];
  }

  public function expandPermissionGroups(): void
  {
    foreach ($this->permissionsData as $idUserRole => $permissionsByRole) {
      foreach ($permissionsByRole as $permission) {
        if (strpos($permission, ':') !== FALSE) {
          list($pGroup, $pGroupItems) = explode(':', $permission);
          if (strpos($pGroupItems, ',') !== FALSE) {
            $pGroupItemsArr = explode(',', $pGroupItems);
            if (count($pGroupItemsArr) > 1) {
              foreach ($pGroupItemsArr as $item) {
                $this->permissionsData[$idUserRole][] = $pGroup . ':' . $item;
              }
            }
          }
        }
      }
    }
  }

  public function set(string $permission, int $idUserRole, bool $isEnabled)
  {
    $this->config()->save(
      "permissions/{$idUserRole}/".str_replace("/", ":", $permission),
      $isEnabled ? "1" : "0"
    );
  }

  public function hasRole(int|string $role): bool
  {
    if (is_string($role)) {
      $userRoleModel = $this->createUserRoleModel();
      if ($userRoleModel) {
        /** @disregard P1012 */
        $idUserRoleByRoleName = array_flip($userRoleModel::USER_ROLES);
        $idRole = (int) $idUserRoleByRoleName[$role];
      } else {
        $idRole = 0;
      }
    } else {
      $idRole = (int) $role;
    }

    return in_array($idRole, $this->authProvider()->getUserRoles());
  }

  public function grantedForRole(string $permission, int|string $userRole): bool
  {
    if (empty($permission)) return TRUE;

    $granted = (bool) in_array($permission, (array) ($this->permissionsData[$userRole] ?? []));

    if (!$granted) {
    }

    return $granted;
  }

  public function granted(string $permission, array $userRoles = [], int $userType = 0): bool
  {
    if ($this->grantAllPermissions) {
      return true;
    } else {
      if (empty($permission)) return true;
      if (count($userRoles) == 0) $userRoles = $this->authProvider()->getUserRoles();
      if ($userType == 0) $userType = $this->authProvider()->getUserType();

      $granted = $this->isAdministrator($userRoles, $userType);

      // check if the premission is granted for one of the roles of the user
      if (!$granted) {
        foreach ($userRoles as $userRole) {
          $granted = $this->grantedForRole($permission, $userRole);
          if ($granted) break;
        }
      }

      // check if the premission is granted "globally" (for each role)
      if (!$granted) {
        $granted = $this->grantedForRole($permission, 0);
      }

      return $granted;
    }

  }

  public function checkPermission(): void
  {
    $this->check($this->permission);
  }

  public function check(string $permission): void
  {
    if (!$this->granted($permission) && !$this->granted(str_replace('\\', '/', $permission))) {
      throw new NotEnoughPermissionsException("Not enough permissions ({$permission}).");
    }
  }

  /**
  * @return array<int, array<int, string>>
  */
  public function loadPermissions(): array
  {
    return [];
  }

  public function isAppPermittedForActiveUser(\Hubleto\Framework\Interfaces\AppInterface $app): bool
  {
    $userRoles = $this->authProvider()->getUserRoles();
    $userType = $this->authProvider()->getUserType();

    if (
      $this->grantAllPermissions
      || $app->permittedForAllUsers
      || $this->isAdministrator($userRoles, $userType)
    ) {
      return true;
    }

    $user = $this->authProvider()->getUser();
    $userApps = @json_decode($user['apps'], true);

    return is_array($userApps) && in_array($app->namespace, $userApps);
  }

  /**
   * Returns TRUE if a user with the given roles and type is an administrator:
   * the user type is one of the administrator types or one of the roles is an administrator role.
   *
   * @param array $userRoles Roles of the user: IDs of the roles, or role records (arrays with `id`),
   *   e.g. ROLES of a user profile.
   * @param int $userType Type of the user.
   *
   * @return bool
   */
  public function isAdministrator(array $userRoles, int $userType): bool
  {
    $userRoles = array_map(fn($role) => (int) (is_array($role) ? ($role['id'] ?? 0) : $role), $userRoles);

    return
      in_array($userType, $this->administratorTypes)
      || count(array_intersect($this->administratorRoles, $userRoles)) > 0
    ;
  }

  /**
   * Returns TRUE if the active user (the user acted as, if acting is active) is an administrator.
   *
   * @return bool
   */
  public function isActiveUserAdministrator(): bool
  {
    return $this->isAdministrator(
      $this->authProvider()->getUserRoles(),
      $this->authProvider()->getUserType()
    );
  }

  /**
   * Throws an exception if the active user is not an administrator.
   *
   * @throws NotEnoughPermissionsException
   *
   * @return void
   */
  public function throwIfNotAdministrator(): void
  {
    if (!$this->isActiveUserAdministrator()) {
      throw new NotEnoughPermissionsException('Only administrators are allowed to do this.');
    }
  }
}

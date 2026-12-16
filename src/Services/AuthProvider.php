<?php

namespace Hubleto\Framework\Services;

use Hubleto\Framework\Core;
use Hubleto\Framework\Interfaces\AuthProviderInterface;
use Hubleto\Framework\Model;
use Hubleto\Framework\Models\User;

/**
 * Default implementation of authentication provider.
 */
class AuthProvider extends Core implements AuthProviderInterface
{

  public $loginAttribute = 'login';
  public $passwordAttribute = 'password';
  public $activeAttribute = 'is_active';
  public $verifyMethod = 'password_verify';

  public bool $logInfo = false;

  public array $user = [];

  /** User loaded by startActAs(), NULL when not acting as another user. */
  protected ?array $actingUser = null;

  /** Context given to startActAs(), e.g. 'api-key:12'. */
  protected string $actAsContext = '';

  /** Attributes that startActAs() can not override, because they decide whether acting is allowed. */
  public const ACT_AS_PROTECTED_ATTRIBUTES = ['id', 'is_active', 'type', 'ROLES'];

  public function init(): void
  {
    $userLanguage = $this->getUserLanguage();
    if (empty($userLanguage)) $userLanguage = 'en';
    $this->config()->set('language', $userLanguage);
  }

  /**
   * [Description for normalizeUserProfile]
   *
   * @param array $user
   * 
   * @return array
   * 
   */
  public function normalizeUserProfile(array $user): array
  {
    return [
      'id' => (int) ($user['id'] ?? 0),
      'email' => (string) ($user['email'] ?? ''),
      'login' => (string) ($user['login'] ?? ''),
      'type' => (int) ($user['type'] ?? 0),
      'is_active' => (bool) ($user['is_active'] ?? false),
    ];
  }

  /**
   * Get user information from the session.
   *
   * @return array
   * 
   */
  public function getUserFromSession(): array
  {
    $tmp = $this->sessionManager()->get('userProfile') ?? [];
    return $this->normalizeUserProfile($tmp);
  }

  /**
   * [Description for updateUserInSession]
   *
   * @param array $user
   * 
   * @return void
   * 
   */
  public function updateUserInSession(array $user): void
  {
    $this->throwIfActingAs();
    $this->sessionManager()->set('userProfile', $user);
  }

  /**
   * [Description for isUserInSession]
   *
   * @return bool
   * 
   */
  public function isUserInSession(): bool
  {
    $user = $this->getUserFromSession();
    return isset($user['id']) && $user['id'] > 0;
  }

  /**
   * [Description for deleteSession]
   *
   * @return [type]
   * 
   */
  function deleteSession()
  {
    $this->sessionManager()->clear();
    $this->user = [];

    setcookie($this->sessionManager()->getSalt() . '-user', '', 0);
    setcookie($this->sessionManager()->getSalt() . '-language', '', 0);
  }

  /**
   * [Description for signIn]
   *
   * @param array $user
   * 
   * @return void
   * 
   */
  public function signIn(array $user)
  {
    $this->throwIfActingAs();

    // New session ID when the session turns from anonymous to authenticated => protection against session fixation.
    // It is done first, so the signed-in user is never stored under the ID that was known before signing in.
    // It is skipped if the user is already in the session: some providers (e.g. Keycloak) call signIn() on every
    // request to refresh the profile, and changing the ID (and deleting the old session) on every request
    // would break requests running in parallel.
    if (!$this->isUserInSession()) {
      $this->sessionManager()->regenerateId();
    }

    $this->user = $user;
    $this->updateUserInSession($user);
  }

  /**
   * [Description for signOut]
   *
   * @return void
   * 
   */
  public function signOut()
  {
    $this->deleteSession();
    $this->router()->redirectTo('?signed-out');
    exit;
  }

  /**
   * [Description for createUserModel]
   *
   * @return Model
   * 
   */
  public function createUserModel(): Model
  {
    return $this->getModel(User::class);
  }

  /**
   * [Description for getActiveUsers]
   *
   * @return array
   * 
   */
  public function getActiveUsers(): array
  {
    return (array) $this->createUserModel()->record
      ->where($this->activeAttribute, '<>', 0)
      ->get()
      ->toArray()
    ;
  }

  public function auth(): void
  {

    /** @var Models\User */
    $userModel = $this->createUserModel();

    if (!$this->isUserInSession()) {
      $login = $this->router()->urlParamAsString('login');
      $password = $this->router()->urlParamAsString('password');
      $rememberLogin = $this->router()->urlParamAsBool('session-persist');

      $login = trim($login);

      if (empty($login) && !empty($_COOKIE[$this->sessionManager()->getSalt() . '-user'])) {
        $login = $userModel->authCookieGetLogin();
      }

      if (!empty($login) && !empty($password)) {
        $users = $userModel->findUsersByLogin($login);

        foreach ($users as $user) {
          $passwordMatch = $userModel->verifyPassword($user, $password);

          if ($passwordMatch) {
            $authResult = $userModel->loadUser($user['id']);
            $this->signIn($authResult);

            if ($rememberLogin) {
              $this->sessionManager()->prolongSession();
            }

            break;

          }
        }
      }
    }

  }

  /**
   * [Description for getUser]
   *
   * @return array
   * 
   */
  public function getUser(): array
  {
    if ($this->actingUser !== null) return $this->normalizeUserProfile($this->actingUser);
    return $this->getUserFromSession();
  }

  /**
   * [Description for getUserFromDatabase]
   *
   * @return array
   * 
   */
  public function getUserFromDatabase(): array
  {
    $mUser = $this->createUserModel();

    return $this->normalizeUserProfile(
      $mUser->record
        ->where($mUser->table . '.id', $this->getUserId())
        ->first()
        ->toArray()
    );
  }

  public function getUserType(): int
  {
    $user = $this->getUser();
    return $user['type'] ?? 0;
  }

  /**
   * Returns IDs of the roles of the user (the user acted as, if acting is active).
   *
   * @return array<int>
   */
  public function getUserRoles(): array
  {
    return array_map(
      fn($role) => (int) (is_array($role) ? ($role['id'] ?? 0) : $role),
      (array) ($this->getUser()['ROLES'] ?? [])
    );
  }

  public function userHasRole(int $idRole): bool
  {
    return in_array($idRole, $this->getUserRoles());
  }

  public function getUserId(): int
  {
    return (int) ($this->getUser()['id'] ?? 0);
  }

  /**
   * Starts acting as the given user for the rest of the current request. The user is not stored in the session.
   * While acting, getUser(), getUserId(), getUserRoles() and all permission checks use this user,
   * and the session can not be changed (see throwIfActingAs()).
   * Allowed only in one of these contexts:
   *   - PHP runs from CLI (crons, CLI commands): any active user;
   *   - an administrator is signed in: any active user;
   *   - a web request with no signed-in user (e.g. the Api app's api/call): only an active user that is NOT an administrator.
   * Every start (and every refused start) is written to the log.
   *
   * @param int $idUser ID of the user to act as.
   * @param string $context Why acting is started, e.g. 'api-key:12'. Written to the log and to audit logs.
   * @param array $userOverrides Attributes of the loaded user replaced for the time of acting, e.g. the active company.
   *   The caller is responsible for validating them. ACT_AS_PROTECTED_ATTRIBUTES can not be overridden.
   *
   * @throws \Hubleto\Framework\Exceptions\NotEnoughPermissionsException If the context does not allow acting as the user.
   * @throws \Hubleto\Framework\Exceptions\GeneralException If acting is already active, the user does not exist or is not active,
   *   or a protected attribute is overridden.
   *
   * @return void
   */
  public function startActAs(int $idUser, string $context = '', array $userOverrides = []): void
  {
    if ($this->actingUser !== null) {
      throw new \Hubleto\Framework\Exceptions\GeneralException('Acting as another user is already active.');
    }

    $protectedOverrides = array_intersect(array_keys($userOverrides), self::ACT_AS_PROTECTED_ATTRIBUTES);
    if (count($protectedOverrides) > 0) {
      throw new \Hubleto\Framework\Exceptions\GeneralException('Can not override these attributes of the acting user: ' . implode(', ', $protectedOverrides) . '.');
    }

    $isCli = php_sapi_name() === 'cli';
    $isUserInSession = $this->isUserInSession();
    $originalUser = $this->getUser();

    $logContext = [
      'originalUser' => $isCli ? 'cli' : ($isUserInSession ? (int) $originalUser['id'] : 'anonymous'),
      'actAsUser' => $idUser,
      'context' => $context,
      'overrides' => array_keys($userOverrides),
      'route' => $this->router()->getRoute(),
      'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
    ];

    try {
      $targetUserRaw = $this->createUserModel()->loadUser($idUser);
    } catch (\Throwable $e) {
      $targetUserRaw = [];
    }
    if (is_array($targetUserRaw) && count($targetUserRaw) > 0) {
      $targetUserRaw = array_merge($targetUserRaw, $userOverrides);
    }
    $targetUser = $this->normalizeUserProfile(is_array($targetUserRaw) ? $targetUserRaw : []);

    if ($idUser <= 0 || $targetUser['id'] !== $idUser || !$targetUser['is_active']) {
      $this->logger()->warning('startActAs refused: user does not exist or is not active.', $logContext);
      throw new \Hubleto\Framework\Exceptions\GeneralException('User to act as does not exist or is not active.');
    }

    $permissionsManager = $this->permissionsManager();
    $isAdministratorSignedIn = $isUserInSession
      && $permissionsManager->isAdministrator((array) ($originalUser['ROLES'] ?? []), (int) ($originalUser['type'] ?? 0));
    $isTargetAdministrator = $permissionsManager->isAdministrator((array) ($targetUser['ROLES'] ?? []), (int) $targetUser['type']);

    if (!$isCli && !$isAdministratorSignedIn && ($isUserInSession || $isTargetAdministrator)) {
      $this->logger()->warning('startActAs refused: not allowed in this context.', $logContext);
      throw new \Hubleto\Framework\Exceptions\NotEnoughPermissionsException('Not allowed to act as this user.');
    }

    $this->actingUser = $targetUserRaw;
    $this->actAsContext = $context;

    $this->logger()->info('startActAs', $logContext);
  }

  /**
   * Stops acting as another user. getUser() returns the user from the session again.
   * Does nothing if not acting.
   *
   * @return void
   */
  public function stopActAs(): void
  {
    if ($this->actingUser === null) return;

    $this->logger()->info('stopActAs', [
      'actAsUser' => (int) ($this->actingUser['id'] ?? 0),
      'context' => $this->actAsContext,
      'route' => $this->router()->getRoute(),
    ]);

    $this->actingUser = null;
    $this->actAsContext = '';
  }

  /**
   * Returns TRUE when acting as another user (between startActAs() and stopActAs()).
   *
   * @return bool
   */
  public function isActingAs(): bool
  {
    return $this->actingUser !== null;
  }

  /**
   * Returns the context given to startActAs(), or an empty string when not acting.
   *
   * @return string
   */
  public function getActAsContext(): string
  {
    return $this->actAsContext;
  }

  /**
   * Throws an exception when acting as another user. Used by methods that write the user into the session:
   * the acting user must never be stored in the session of the signed-in user (if any).
   *
   * @throws \Hubleto\Framework\Exceptions\NotEnoughPermissionsException When acting as another user.
   *
   * @return void
   */
  protected function throwIfActingAs(): void
  {
    if ($this->actingUser !== null) {
      throw new \Hubleto\Framework\Exceptions\NotEnoughPermissionsException('The session can not be changed while acting as another user.');
    }
  }

  public function getUserEmail(): string
  {
    return (string) ($this->getUser()['email'] ?? '');
  }

  public function forgotPassword(): void
  {
  }

  public function resetPassword(): void
  {
  }

  /**
   * [Description for getUserLanguage]
   *
   * @return string
   * 
   */
  public function getUserLanguage(): string
  {
    $user = $this->getUserFromSession() ?? [];
    if (isset($user['language']) && strlen($user['language']) == 2) {
      return $user['language'];
    } else if (isset($_COOKIE['language']) && strlen($_COOKIE['language']) == 2) {
      return $_COOKIE['language'];
    } else {
      $language = $this->config()->getAsString('language', 'en');
      if (strlen($language) !== 2) $language = 'en';
      return $language;
    }
  }

  /**
   * [Description for setUserLanguage]
   *
   * @param string $language
   * 
   * @return void
   * 
   */
  public function setUserLanguage(string $language): void {
    $user = $this->getUser();
    $user['language'] = $language;
    $this->updateUserInSession($user);
  }


  /**
   * [Description for initiateRememberMe]
   *
   * @return void
   * 
   */
  public function initiateRememberMe(): void {
    // to be overriden
  }

  /**
   * [Description for authenticateRememberedUser]
   *
   * @return bool
   * 
   */
  public function authenticateRememberedUser(): bool {
    // to be overriden
    return false;
  }

}

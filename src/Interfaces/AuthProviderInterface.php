<?php

namespace Hubleto\Framework\Interfaces;

interface AuthProviderInterface {
  public array $user { get; set; }

  public function init(): void;
  public function createUserModel(): \Hubleto\Framework\Model;
  public function normalizeUserProfile(array $user): array;
  public function getUserFromSession(): array;
  public function updateUserInSession(array $user): void;
  public function isUserInSession(): bool;
  public function deleteSession();
  public function signIn(array $user);
  public function signOut();
  public function getActiveUsers(): array;
  public function auth(): void;
  public function forgotPassword(): void;
  public function resetPassword(): void;
  public function getUser(): array;
  public function getUserFromDatabase(): array;
  public function getUserType(): int;
  public function getUserRoles(): array;
  public function userHasRole(int $idRole): bool;
  public function getUserId(): int;
  public function getUserEmail(): string;
  public function setUserLanguage(string $language): void;
  public function getUserLanguage(): string;
  public function authenticateRememberedUser(): bool;
  public function initiateRememberMe(): void;
  public function startActAs(int $idUser, string $context = '', array $userOverrides = []): void;
  public function stopActAs(): void;
  public function isActingAs(): bool;
  public function getActAsContext(): string;

}
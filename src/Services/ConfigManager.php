<?php

namespace Hubleto\Framework\Services;

use Hubleto\Framework\Interfaces\ConfigManagerInterface;
use Hubleto\Framework\Core;

/**
 * Configuration management for the Hubleto project.
 */
class ConfigManager extends Core implements ConfigManagerInterface
{
  /**
   * Paths (without the prefix) which may be written also while acting as another user (see throwIfWriteNotAllowedWhileActing()).
   * Only technical data with no effect on permissions or settings belongs here.
   */
  public const WRITABLE_WHILE_ACTING = [
    \Hubleto\Framework\Model::CONFIG_PATH_INVALIDATED_AT, // time of the invalidation of the lookup cache, saved on each create, update and delete (see Model::invalidateLookupCache())
  ];

  protected array $configData = [];
  protected array $configDataFull = [];
  private string $prefix = '';

  /**
   * [Description for forModel]
   *
   * @param string $modelClass
   * 
   * @return ConfigManager
   * 
   */
  public function forModel(string $modelClass): ConfigManager
  {
    /** @var ConfigManagerInterface */
    $new = new (get_class($this));
    $new->setConfig($this->configData);
    $new->setPrefix('models/' . $modelClass . '/');
    return $new;
  }

  /**
   * [Description for forApp]
   *
   * @param string $appClass
   * 
   * @return ConfigManager
   * 
   */
  public function forApp(string $appClass): ConfigManager
  {
    /** @var ConfigManagerInterface */
    $new = new (get_class($this));
    $new->setConfig($this->configData);
    $new->setPrefix('apps/' . str_replace('\\Loader', '', $appClass) . '/');
    return $new;
  }

  /**
   * [Description for setPrefix]
   *
   * @param string $prefix
   * 
   * @return void
   * 
   */
  public function setPrefix(string $prefix): void
  {
    $this->prefix = $prefix;
  }

  /**
   * [Description for getPrefix]
   *
   * @return string
   * 
   */
  public function getPrefix(): string
  {
    return $this->prefix;
  }

  /**
   * [Description for setConfig]
   *
   * @param array $configData
   * 
   * @return void
   * 
   */
  public function setConfig(array $configData)
  {
    $this->configData = $configData;
    $this->set('requestUri', $_SERVER['REQUEST_URI'] ?? "");
  }

  /**
   * [Description for empty]
   *
   * @param string $path
   * 
   * @return bool
   * 
   */
  public function empty(string $path): bool
  {
    if (!isset($this->configData[$path])) return false;
    else return empty($this->configData[$path]);
  }

  /**
   * [Description for get]
   *
   * @param string $path
   * @param null $default
   * 
   * @return mixed
   * 
   */
  public function get(string $path = '', $default = null, bool $useFullConfig = false): mixed
  {
    $path = $this->prefix . $path;

    if ($path === '') return $useFullConfig ? $this->configDataFull : $this->configData;
    else {
      $config = $useFullConfig ? $this->configDataFull : $this->configData;
      foreach (explode('/', $path) as $key => $value) {
        if (isset($config[$value])) {
          $config = $config[$value];
        } else {
          $config = null;
        }
      }
      return ($config === null ? $default : $config);
    }
  }

  /**
   * [Description for getAsString]
   *
   * @param string $path
   * @param string $defaultValue
   * 
   * @return string
   * 
   */
  public function getAsString(string $path, string $defaultValue = ''): string
  {
    return (string) $this->get($path, $defaultValue);
  }

  /**
   * [Description for getAsInteger]
   *
   * @param string $path
   * @param int $defaultValue
   * 
   * @return int
   * 
   */
  public function getAsInteger(string $path, int $defaultValue = 0): int
  {
    return (int) $this->get($path, $defaultValue);
  }

  /**
   * [Description for getAsFloat]
   *
   * @param string $path
   * @param float $defaultValue
   * 
   * @return float
   * 
   */
  public function getAsFloat(string $path, float $defaultValue = 0): float
  {
    return (float) $this->get($path, $defaultValue);
  }

  /**
   * [Description for getAsBool]
   *
   * @param string $path
   * @param bool $defaultValue
   * 
   * @return bool
   * 
   */
  public function getAsBool(string $path, bool $defaultValue = false): bool
  {
    return (bool) $this->get($path, $defaultValue);
  }

  /**
   * [Description for getAsArray]
   *
   * @param string $path
   * @param array $defaultValue
   * 
   * @return array
   * 
   */
  public function getAsArray(string $path, array $defaultValue = []): array
  {
    return (array) $this->get($path, $defaultValue);
  }

  /**
   * [Description for getAsJson]
   *
   * @param string $path
   * @param array $defaultValue
   * 
   * @return array
   * 
   */
  public function getAsJson(string $path, array $defaultValue = []): array
  {
    return @json_decode($this->getAsString($path, ''), true) ?? $defaultValue;
  }





  /**
   * [Description for set]
   *
   * @param string $path
   * @param mixed $value
   * 
   * @return void
   * 
   */
  public function set(string $path, mixed $value): void
  {
    $path_array = explode('/', (empty($this->prefix) ? '' : $this->prefix . '/') . $path);

    $cfg = &$this->configData;
    foreach ($path_array as $path_level => $path_slice) {
      if ($path_level == count($path_array) - 1) {
        $cfg[$path_slice] = $value;
      } else {
        if (empty($cfg[$path_slice])) {
          $cfg[$path_slice] = null;
        }
        $cfg = &$cfg[$path_slice];
      }
    }
  }

  /**
   * [Description for save]
   *
   * @param string $path
   * @param string $value
   * 
   * @return void
   * 
   */
  public function save(string $path, string $value): void
  {
    $this->throwIfWriteNotAllowedWhileActing((empty($this->prefix) ? '' : $this->prefix . '/') . $path);

    try {
      $pathWithPrefix = (empty($this->prefix) ? '' : $this->prefix . '/') . $path;
      if (!empty($pathWithPrefix)) {
        $this->db()->execute("
          insert into `config` set `path` = :path, `value` = :value
          on duplicate key update `path` = :path, `value` = :value
        ", ['path' => $pathWithPrefix, 'value' => $value]);

        $this->set($path, $value);
      }
    } catch (\Exception $e) {
    }
  }

  /**
   * [Description for saveForUser]
   *
   * @param string $path
   * @param string $value
   * 
   * @return void
   * 
   */
  /**
   * Throws an exception when acting as another user (see AuthProvider::startActAs()) and the path is neither
   * a personal setting of the acting user (`user/{idActingUser}/...`) nor in WRITABLE_WHILE_ACTING. Config holds e.g. role permissions,
   * so it must not be changed e.g. by API calls made on behalf of a user.
   *
   * @param string $pathWithPrefix Full path of the config value, including the prefix.
   *
   * @throws \Hubleto\Framework\Exceptions\NotEnoughPermissionsException
   *
   * @return void
   */
  protected function throwIfWriteNotAllowedWhileActing(string $pathWithPrefix): void
  {
    $authProvider = $this->authProvider();

    if (!$authProvider->isActingAs()) return;

    $prefix = empty($this->prefix) ? '' : $this->prefix . '/';
    foreach (self::WRITABLE_WHILE_ACTING as $writablePath) {
      if (str_starts_with($pathWithPrefix, $prefix . $writablePath)) return;
    }

    if (!str_starts_with($pathWithPrefix, 'user/' . $authProvider->getUserId() . '/')) {
      throw new \Hubleto\Framework\Exceptions\NotEnoughPermissionsException('Config can not be changed while acting as another user.');
    }
  }

  public function saveForUser(string $path, string $value): void
  {
    $this->save('user/' . $this->authProvider()->getUserId() . '/' . $path, $value);
  }

  /**
   * [Description for delete]
   *
   * @param mixed $path
   * 
   * @return void
   * 
   */
  public function delete($path): void
  {
    $this->throwIfWriteNotAllowedWhileActing((empty($this->prefix) ? '' : $this->prefix . '/') . $path);

    try {
      $pathWithPrefix = (empty($this->prefix) ? '' : $this->prefix . '/') . $path;
      if (!empty($pathWithPrefix)) {
        $this->db()->execute("delete from `config` where `path` = :path", ['path' => $pathWithPrefix]);
      }
    } catch (\Exception $e) {
      if ($e->getCode() == '42S02') { // Base table not found
        // do nothing
      } else {
        throw $e; // forward exception to be processed by Hubleto framework
      }
    }
  }

  /**
   * [Description for init]
   *
   * @return void
   * 
   */
  public function init(): void
  {
    if (!$this->db()->isConnected) return;

    try {
      $cfgs = $this->db()->fetchAll("select * from `config`");

      foreach ($cfgs as $cfg) {
        $tmp = &$this->configData;
        $pathParts = explode("/", $cfg['path']);
        foreach ($pathParts as $partKey => $pathPart) {
          if (!isset($tmp[$pathPart])) {
            if ($partKey == count($pathParts) - 1) {
              $tmp[$pathPart] = null;
            } else {
              $tmp[$pathPart] = [];
            }
          }
          $tmp = &$tmp[$pathPart];
        }

        if ($tmp === null) $tmp = $cfg['value'];
      }
    } catch (\Throwable $e) {
      // do nothing
      // if ($e->getCode() == '42S02') { // Base table not found
      //   // do nothing
      // } else {
      //   throw $e; // forward exception to be processed further
      // }
    }

    $this->configDataFull = $this->configData;
  }

  /**
   * [Description for filterByUser]
   *
   * @return void
   * 
   */
  public function filterByUser(): void
  {
    $idUser = $this->authProvider()->getUserId();
    if (isset($this->configData['user'][$idUser]) && is_array($this->configData['user'][$idUser])) {
      $this->configData = array_merge_recursive($this->configData, $this->configData['user'][$idUser]);
      unset($this->configData['user']);
    }
  }

}
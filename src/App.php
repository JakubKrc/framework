<?php

namespace Hubleto\Framework;

use Hubleto\Framework\Enums\InstalledMigrationEnum;
use Hubleto\Framework\Interfaces\AppManagerInterface;
use Hubleto\Framework\Interfaces\ModelInterface;

/**
 * Encapsulation for Hubleto app.
 */
class App extends Core implements Interfaces\AppInterface
{
  public const DEFAULT_INSTALLATION_CONFIG = [
    'sidebarOrder' => 500,
  ];

  public const APP_TYPE_COMMUNITY = 'community';
  public const APP_TYPE_PREMIUM = 'premium';
  public const APP_TYPE_EXTERNAL = 'external';

  /**
   * Basic identification of the app. More details at https://developer.hubleto.eu/docs/apps/manifest
   *
   * @var array
   */
  public array $manifest = [];

  /**
   * If set to `false`, app is not accessible.
   * Apps get enabled in `AppManager`.
   *
   * @var bool
   */
  public bool $enabled = false;

  /**
   * If set to `false`, app cannot be disabled.
   * Some core apps (e.g., `Desktop`) have this set to `false`.
   *
   * @var bool
   */
  public bool $canBeDisabled = true;

  /**
   * If set to `true`, permission checking is not performed for this app.`
   *
   * @var bool
   */
  public bool $permittedForAllUsers = false;

  /**
   * Path to source code of this app. Usefull when accessing app's resources.
   *
   * @var string
   */
  public string $srcFolder = '';

  /**
   * TWIG namespace of this app.
   *
   * @var string
   */
  public string $viewNamespace = '';

  /**
   * App's PHP namespace.
   *
   * @var string
   */
  public string $namespace = '';

  /**
   * App's full classname.
   *
   * @var string
   */
  public string $fullName = '';

  /**
   * App's short name, extracted from the namespace.
   *
   * @var string
   */
  public string $shortName = '';

  /**
   * If set to `true`, app is activated in the UI. Only enabled app can be activated.
   * Only one app can be activated at a time.
   *
   * @var bool
   */
  public bool $isActivated = false;

  /**
   * Path to TWIG view for rendering the apps's sidebar.
   *
   * @var string
   */
  public string $sidebarView = '';

  /** @var array<int, array<\Hubleto\Framework\App, array>> */
  private array $settings = [];

  /**
   * List of app's search switches used in global Hubleto fulltext search.
   *
   * @var array
   */
  public array $searchSwitches = [];

  /**
   * Default app's constructor.
   *
   * 
   */
  public function __construct()
  {
    parent::__construct();

    $reflection = new \ReflectionClass($this);

    $this->srcFolder = pathinfo((string) $reflection->getFilename(), PATHINFO_DIRNAME);
    $this->namespace = $reflection->getNamespaceName();
    $this->fullName = $reflection->getName();
    $this->translationContext = strtolower(str_replace('\\', '-', $this->fullName));
    $this->translationContextInner = 'manifest';

    $this->shortName = $this->fullName;
    $this->shortName = str_replace('Hubleto\\App\\', '', str_replace('\\Loader', '', $this->shortName));
    $this->shortName = substr($this->shortName, strpos($this->shortName, '\\'));
    $this->shortName = str_replace('/', '', $this->shortName);
    $this->shortName = str_replace('\\', '', $this->shortName);

    $this->viewNamespace = $this->namespace;
    $this->viewNamespace = str_replace('\\', ':', $this->viewNamespace);

    $this->manifest = $this->loadManifest($this->srcFolder . '/manifest.yaml');

    $this->validateManifest();

  }

  /**
   * Parsed manifests of all apps cached in one file: [ path to manifest.yaml => [ 'modified' => ..., 'manifest' => [...] ] ].
   * Loaded once per request by loadManifest().
   *
   * @var array<string, array>|null
   */
  protected static ?array $manifestCache = null;

  /** If true, manifest cache will be saved at the end of the request. */
  protected static bool $manifestCacheChanged = false;

  /**
   * Returns path to the file with cached manifests (in the tmp folder) or an empty string if there is no tmp folder.
   * The tmp folder is the same as Env::$tmpFolder, but it is read from the config to not create Env before the config is set.
   *
   * @return string
   */
  protected function getManifestCacheFile(): string
  {
    try {
      $tmpFolder = $this->config()->getAsString('tmpFolder');
      $projectFolder = $this->config()->getAsString('projectFolder');
      if (empty($tmpFolder) && !empty($projectFolder)) $tmpFolder = $projectFolder . '/tmp';
      return empty($tmpFolder) ? '' : $tmpFolder . '/manifests.php';
    } catch (\Throwable $e) {
      return '';
    }
  }

  /**
   * Loads the manifest of the app. Apps are constructed in every request, so parsed manifests of all apps
   * are cached in one PHP file in the tmp folder (cached by opcache). The YAML is parsed again only when
   * manifest.yaml changes.
   *
   * @param string $manifestFile Path to manifest.yaml.
   *
   * @return array Parsed manifest, empty if the file does not exist.
   */
  public function loadManifest(string $manifestFile): array
  {
    $manifestModified = @filemtime($manifestFile);
    if ($manifestModified === false) return [];

    $cacheFile = $this->getManifestCacheFile();

    if (self::$manifestCache === null) {
      $cached = ($cacheFile != '' && is_file($cacheFile)) ? @include $cacheFile : [];
      self::$manifestCache = is_array($cached) ? $cached : [];
    }

    $cached = self::$manifestCache[$manifestFile] ?? null;
    if (is_array($cached) && ($cached['modified'] ?? 0) === $manifestModified && is_array($cached['manifest'] ?? null)) {
      return $cached['manifest'];
    }

    $manifest = (array) \Symfony\Component\Yaml\Yaml::parse((string) file_get_contents($manifestFile));

    self::$manifestCache[$manifestFile] = [
      'modified' => $manifestModified,
      'manifest' => $manifest,
    ];

    // saved once at the end of the request, not after each parsed manifest
    if ($cacheFile != '' && !self::$manifestCacheChanged) {
      self::$manifestCacheChanged = true;
      register_shutdown_function([self::class, 'saveManifestCache'], $cacheFile);
    }

    return $manifest;
  }

  /**
   * Saves parsed manifests loaded by loadManifest(). Called at the end of the request, if any manifest was parsed.
   *
   * @param string $cacheFile
   *
   * @return void
   */
  public static function saveManifestCache(string $cacheFile): void
  {
    if (!self::$manifestCacheChanged || !is_array(self::$manifestCache)) return;
    self::$manifestCacheChanged = false;

    $cacheFolder = dirname($cacheFile);
    if (!is_dir($cacheFolder)) @mkdir($cacheFolder, 0775, true);

    // written to a temporary file first, so that other requests never include a half-written file
    $tmpFile = $cacheFile . '.' . uniqid('', true) . '.tmp';
    $content = '<?php return ' . var_export(self::$manifestCache, true) . ';';

    if (@file_put_contents($tmpFile, $content) !== false) {
      if (@rename($tmpFile, $cacheFile)) {
        if (function_exists('opcache_invalidate')) @opcache_invalidate($cacheFile, true);
      } else {
        @unlink($tmpFile);
      }
    }
  }

  /**
   * [Description for validateManifest]
   *
   * @return void
   * 
   */
  public function validateManifest()
  {
    $missing = [];
    if (empty($this->manifest['namespace'])) {
      $missing[] = 'namespace';
    }
    if (empty($this->manifest['appType'])) {
      $missing[] = 'appType';
    }
    if (empty($this->manifest['rootUrlSlug'])) {
      $missing[] = 'rootUrlSlug';
    }
    if (empty($this->manifest['name'])) {
      $missing[] = 'name';
    }
    if (empty($this->manifest['highlight'])) {
      $missing[] = 'highlight';
    }
    if (empty($this->manifest['icon'])) {
      $missing[] = 'icon';
    }

    if (count($missing) > 0) {
      throw new \Exception("{$this->fullName}: Some properties are missing in manifest (" . join(", ", $missing) . ").");
    }

    if (!str_starts_with($this->manifest['namespace'], 'Hubleto\\App')) {
      throw new \Exception("{$this->fullName}: Namespace must start with 'Hubleto\\App'.");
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
    // An installation can rename the app with the config "name", e.g. in appsToInstall of the init config.
    $nameFromConfig = $this->configAsString('name');
    if ($nameFromConfig !== '') {
      $this->manifest['nameTranslated'] = $nameFromConfig;
    } else {
      $this->manifest['nameTranslated'] = $this->translate($this->manifest['name'], [], 'manifest');
    }
    $this->manifest['highlightTranslated'] = $this->translate($this->manifest['highlight'], [], 'manifest');

    $this->renderer()->addNamespace($this->srcFolder . '/Views', $this->viewNamespace);
  }

  /**
   * [Description for onBeforeRender]
   *
   * @return void
   * 
   */
  public function onBeforeRender(): void
  {
  }

  /**
   * [Description for getRootUrlSlug]
   *
   * @return string
   * 
   */
  public function getRootUrlSlug(): string
  {
    return $this->manifest['rootUrlSlug'] ?? '';
  }

  /**
   * [Description for getSidebarBadgeNumber]
   *
   * @return int
   * 
   */
  public function getSidebarBadgeNumber(): int
  {
    return 0;
  }

  /**
   * [Description for getWelcomeScreenMessages]
   *
   * @return array
   * 
   */
  public function getWelcomeScreenMessages(): array
  {
    return [];
  }

  // /**
  //  * [Description for translate]
  //  *
  //  * @param string $string
  //  * @param array $vars
  //  * @param string $context
  //  * 
  //  * @return string
  //  * 
  //  */
  // public function translate(string $string, array $vars = [], string $context = 'root'): string
  // {
  //   return $this->translator()->translate($string, $vars, $this->fullName . '::' . $context);
  // }

  /**
   * [Description for upgradeSchema]
   *
   * @param int $round
   * 
   * @return void
   * 
   */
  public function installApp(int $round): void
  {
    if ($round == 1) {
      // to be overriden
    }
  }

  /**
   * [Description for getAvailableControllerClasses]
   *
   * @return array
   * 
   */
  public function getAvailableControllerClasses(): array
  {
    $controllerClasses = [];

    $controllersFolder = $this->srcFolder . '/Controllers';
    if (is_dir($controllersFolder)) {
      $controllers = Helper::scanDirRecursively($controllersFolder);
      foreach ($controllers as $controller) {
        $cClass = $this->namespace . '/Controllers/' . $controller;
        $cClass = str_replace('/', '\\', $cClass);
        $cClass = str_replace('.php', '', $cClass);
        if (class_exists($cClass)) {
          $controllerClasses[] = $cClass;
        }
      }
    }

    return $controllerClasses;
  }

  /**
   * [Description for getAvailableModelClasses]
   *
   * @return array
   * 
   */
  public function getAvailableModelClasses(): array
  {
    $modelClasses = [];

    $modelsFolder = $this->srcFolder . '/Models';
    if (is_dir($modelsFolder)) {
      $models = scandir($modelsFolder);
      foreach ($models as $model) {
        $mClass = $this->namespace . '/Models/' . $model;
        $mClass = str_replace('/', '\\', $mClass);
        $mClass = str_replace('.php', '', $mClass);
        if (class_exists($mClass)) {
          try {
            $mObj = $this->getService($mClass);
            $modelClasses[] = $mClass;
          } catch (\Throwable) {
          }
        }
      }
    }

    return $modelClasses;

  }

  /**
   * [Description for installDefaultPermissions]
   *
   * @return void
   * 
   */
  public function installDefaultPermissions(): void
  {
    $permissions = [];

    $controllersFolder = $this->srcFolder . '/Controllers';
    if (is_dir($controllersFolder)) {
      $controllers = Helper::scanDirRecursively($controllersFolder);
      foreach ($controllers as $controller) {
        $cClass = $this->namespace . '/Controllers/' . $controller;
        $cClass = str_replace('/', '\\', $cClass);
        $cClass = str_replace('.php', '', $cClass);
        if (class_exists($cClass)) {
          $cObj = $this->getService($cClass);
          if (isset($cObj->permission)) {
            $permissions[] = $cObj->permission;
          }
        }
      }
    }

    $mPermission = $this->getModel(\Hubleto\App\Community\Settings\Models\Permission::class);

    // existing permissions are skipped, so that the app can be installed repeatedly (e.g. with forceInstall)
    foreach (array_unique($permissions) as $permission) {
      if ($mPermission->record->where('permission', $permission)->count() > 0) continue;
      $mPermission->record->recordCreate([
        "permission" => $permission
      ]);
    }
  }

  /**
   * [Description for assignPermissionsToRoles]
   *
   * @return void
   * 
   */
  public function assignPermissionsToRoles(): void
  {

    /** @var \Hubleto\Framework\Models\UserRole */
    $mUserRole = $this->permissionsManager()->createUserRoleModel();

    /** @var \Hubleto\Framework\Models\RolePermission */
    $mRolePermission = $this->permissionsManager()->createRolePermissionModel();

    $userRoles = $mUserRole->record->get()->toArray();
    foreach ($userRoles as $role) {
      $mRolePermission->grantPermissionByString($role['id'], 'Hubleto/Framework/Controllers/Api/Table/Describe');
      $mRolePermission->grantPermissionByString($role['id'], 'Hubleto/Framework/Controllers/Api/Form/Describe');
      $mRolePermission->grantPermissionByString($role['id'], 'Hubleto/Framework/Controllers/Api/Record/Get');
      $mRolePermission->grantPermissionByString($role['id'], 'Hubleto/Framework/Controllers/Api/Record/Delete');
      $mRolePermission->grantPermissionByString($role['id'], 'Hubleto/Framework/Controllers/Api/Record/GetList');
      $mRolePermission->grantPermissionByString($role['id'], 'Hubleto/Framework/Controllers/Api/Record/Lookup');
      $mRolePermission->grantPermissionByString($role['id'], 'Hubleto/Framework/Controllers/Api/Record/Save');
    }

    // $controllerClasses = $this->getAvailableControllerClasses();
    // foreach ($controllerClasses as $controllerClass) {
    //   $cObj = $this->getController($controllerClass);
    //   foreach ($userRoles as $role) {
    //     $mRolePermission->grantPermissionByString($role['id'], $cObj->fullName);
    //   }
    // }

  }

  /**
   * [Description for generateDemoData]
   *
   * @return void
   * 
   */
  public function generateDemoData(): void
  {
    // to be overriden
  }

  /**
   * [Description for renderAlerts]
   *
   * @return string
   * 
   */
  public function renderAlerts(): string
  {
    return '';
  }

  /**
   * [Description for renderSecondSidebar]
   *
   * @return string
   * 
   */
  public function renderSecondSidebar(): string
  {
    return '';
  }

  /**
   * Implements fulltext search functionality for the app
   *
   * @param array $expressions List of expressions to be searched and glued with logical 'or'.
   * 
   * @return array
   * 
   */
  /**
   * [Description for search]
   *
   * @param array $expressions
   * 
   * @return array
   * 
   */
  public function search(array $expressions): array
  {
    return [];
  }

  /**
   * [Description for addSetting]
   *
   * @param \Hubleto\Framework\Interfaces\AppInterface $app
   * @param array $setting
   * 
   * @return void
   * 
   */
  public function addSetting(\Hubleto\Framework\Interfaces\AppInterface $app, array $setting): void
  {
    $this->settings[] = [$app, $setting];
  }

  /**
   * [Description for getSettings]
   *
   * @return array
   * 
   */
  public function getSettings(): array
  {
    $settings = [];
    foreach ($this->settings as $setting) {
      $settings[] = $setting[1];
    }

    $titles = array_column($settings, 'title');
    array_multisort($titles, SORT_ASC, $settings);
    return $settings;
  }

  /**
   * [Description for getFullConfigPath]
   *
   * @param string $path
   * 
   * @return string
   * 
   */
  public function getFullConfigPath(string $path): string
  {
    return 'apps/' . $this->appManager()->getAppNamespaceForConfig($this->namespace) . '/' . $path;
  }

  /**
   * [Description for saveConfig]
   *
   * @param string $path
   * @param string $value
   * 
   * @return void
   * 
   */
  public function saveConfig(string $path, string $value = ''): void
  {
    $this->config()->save($this->getFullConfigPath($path), $value);
  }

  /**
   * [Description for saveConfigForUser]
   *
   * @param string $path
   * @param string $value
   * 
   * @return void
   * 
   */
  public function saveConfigForUser(string $path, string $value = ''): void
  {
    $this->config()->saveForUser($this->getFullConfigPath($path), $value);
  }

  /**
   * [Description for configAsString]
   *
   * @param string $path
   * @param string $defaultValue
   * 
   * @return string
   * 
   */
  public function configAsString(string $path, string $defaultValue = ''): string
  {
    return (string) $this->config()->get($this->getFullConfigPath($path), $defaultValue);
  }

  /**
   * [Description for configAsInteger]
   *
   * @param string $path
   * @param int $defaultValue
   * 
   * @return int
   * 
   */
  public function configAsInteger(string $path, int $defaultValue = 0): int
  {
    return (int) $this->config()->get($this->getFullConfigPath($path), $defaultValue);
  }

  /**
   * [Description for configAsFloat]
   *
   * @param string $path
   * @param float $defaultValue
   * 
   * @return float
   * 
   */
  public function configAsFloat(string $path, float $defaultValue = 0): float
  {
    return (float) $this->config()->get($this->getFullConfigPath($path), $defaultValue);
  }

  /**
   * [Description for configAsBool]
   *
   * @param string $path
   * @param bool $defaultValue
   * 
   * @return bool
   * 
   */
  public function configAsBool(string $path, bool $defaultValue = false): bool
  {
    return (bool) $this->config()->get($this->getFullConfigPath($path), $defaultValue);
  }

  /**
   * [Description for configAsArray]
   *
   * @param string $path
   * @param array $defaultValue
   * 
   * @return array
   * 
   */
  public function configAsArray(string $path, array $defaultValue = []): array
  {
    return (array) $this->config()->get($path, $defaultValue);
  }

  /**
   * [Description for setConfigAsString]
   *
   * @param string $path
   * @param string $value
   * 
   * @return void
   * 
   */
  public function setConfigAsString(string $path, string $value = ''): void
  {
    $this->config()->set($this->getFullConfigPath($path), $value);
  }

  /**
   * [Description for setConfigAsInteger]
   *
   * @param string $path
   * @param int $value
   * 
   * @return void
   * 
   */
  public function setConfigAsInteger(string $path, int $value = 0): void
  {
    $this->config()->set($this->getFullConfigPath($path), $value);
  }

  /**
   * [Description for setConfigAsFloat]
   *
   * @param string $path
   * @param float $value
   * 
   * @return void
   * 
   */
  public function setConfigAsFloat(string $path, float $value = 0): void
  {
    $this->config()->set($this->getFullConfigPath($path), $value);
  }

  /**
   * [Description for setConfigAsBool]
   *
   * @param string $path
   * @param bool $value
   * 
   * @return void
   * 
   */
  public function setConfigAsBool(string $path, bool $value = false): void
  {
    $this->config()->set($this->getFullConfigPath($path), $value);
  }

  /**
   * [Description for setConfigAsArray]
   *
   * @param string $path
   * @param array $value
   * 
   * @return void
   * 
   */
  public function setConfigAsArray(string $path, array $value = []): void
  {
    $this->config()->set($this->getFullConfigPath($path), $value);
  }

  /**
   * [Description for dangerouslyInjectDesktopHtmlContent]
   *
   * @param string $where
   * 
   * @return string
   * 
   */
  public function dangerouslyInjectDesktopHtmlContent(string $where): string
  {
    return '';
  }

  /**
   * [Description for addSearchSwitch]
   *
   * @param string $switch
   * @param string $name
   * 
   * @return void
   * 
   */
  public function addSearchSwitch(string $switch, string $name): void
  {
    $this->searchSwitches[$switch] = $name;
  }

  /**
   * [Description for canHandleSearchSwith]
   *
   * @param string $switch
   * 
   * @return bool
   * 
   */
  public function canHandleSearchSwith(string $switch): bool
  {
    return isset($this->searchSwitches[$switch]);
  }

  /**
   * [Description for collectExtendibles]
   *
   * @param string $extendibleName
   * 
   * @return array
   * 
   */
  public function collectExtendibles(string $extendibleName): array
  {
    $items = [];
    foreach ($this->appManager()->getEnabledApps() as $app) {
      try {
        $extendible = $this->getService($app->namespace . '\\Extendibles\\' . $extendibleName);
        $extendible->app = $app;
        if ($extendible instanceof Extendible) {
          $items = [...$items, ...$extendible->getItems()];
        }
      } catch (\Throwable $e) {
        // do nothing
      }
    }

    return $items;
  }

  public function installForeignKeys(): void
  {
    $queue = $this->getAvailableModelClasses();

    foreach ($queue as $mClass) {
      $mObj = new $mClass;

      if (!($mObj instanceof ModelInterface)) {
        throw new \Exception("Class '{$mClass}' does not implement ModelInterface.");
      }

      $mObj->upgradeForeignKeys();

    }
  }

}

<?php

namespace Hubleto\Framework\Services;

use Hubleto\Framework\Interfaces\EnvInterface;
use Hubleto\Framework\Core;

/**
 * Storage for environment-specific configuration.
 */
class Env extends Core implements EnvInterface
{

  public string $projectFolder = '';
  public string $projectUrl = '';

  public string $secureFolder = '';
  public string $uploadFolder = '';
  public string $tmpFolder = '';

  public string $srcFolder = '';
  public string $releaseFolder = '.';

  public string $uploadUrl = '';
  public string $assetsUrl = '';
  public string $assetsCompiledUrl = '';
  public string $assetsThemesUrl = '';

  public string $requestedUri = "";

  public function __construct()
  {
    parent::__construct();

    $reflection = new \ReflectionClass($this);
    $this->srcFolder = pathinfo((string) $reflection->getFilename(), PATHINFO_DIRNAME);

    $this->projectFolder = $this->config()->getAsString('projectFolder');
    $this->projectUrl = $this->config()->getAsString('projectUrl');

    $this->secureFolder = $this->config()->getAsString('secureFolder');
    if (empty($this->secureFolder)) $this->secureFolder = $this->projectFolder . '/secure';

    $this->uploadFolder = $this->config()->getAsString('uploadFolder');
    if (empty($this->uploadFolder)) $this->uploadFolder = $this->projectFolder . '/upload';

    $this->tmpFolder = $this->config()->getAsString('tmpFolder');
    if (empty($this->tmpFolder)) $this->tmpFolder = $this->projectFolder . '/tmp';

    $this->uploadUrl = $this->config()->getAsString('uploadUrl');
    $this->assetsUrl = $this->config()->getAsString('assetsUrl');
    $this->assetsCompiledUrl = $this->config()->getAsString('assetsCompiledUrl', $this->assetsUrl . '/compiled');
    $this->assetsThemesUrl = $this->config()->getAsString('assetsThemesUrl', $this->assetsUrl . '/css/themes');

    if (php_sapi_name() !== 'cli') {
      if (!empty($_GET['route'])) {
        $this->requestedUri = $_GET['route'];
      } else if ($this->config()->getAsString('rewriteBase') == "/") {
        $this->requestedUri = ltrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), "/");
      } else {
        $this->requestedUri = str_replace(
          $this->config()->getAsString('rewriteBase'),
          "",
          parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)
        );
      }

    }
  }

  /**
   * Returns TRUE if the current request came over HTTPS (`$_SERVER['HTTPS']` or port 443).
   * Headers set by proxies (e.g. X-Forwarded-Proto) are not trusted, because any client can send them.
   *
   * @return bool
   */
  public function isHttps(): bool
  {
    $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    return ($https !== '' && $https !== 'off') || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
  }

}
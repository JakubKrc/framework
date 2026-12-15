<?php

namespace Hubleto\Framework\Db;

use Hubleto\Framework\EloquentRecordManager;
use Hubleto\Framework\Exceptions\NotEnoughPermissionsException;

/**
 * Eloquent builder used by all record managers (see EloquentRecordManager::newEloquentBuilder()).
 * Refuses all writes (insert, update, delete, ...) to models with `$readonlyWhileUserActingIsActive = true`
 * while AuthProvider::isActingAs() is TRUE. Writes made by Eloquent models (create(), save(), delete())
 * go through this builder too.
 * Not covered: raw SQL executed via db()->execute() and pivot tables written via BelongsToMany relations.
 */
class EloquentBuilder extends \Illuminate\Database\Eloquent\Builder
{

  /** Methods of the query builder that write and are forwarded via __call(). Lowercase. */
  public const FORWARDED_WRITE_METHODS = [
    'insert',
    'insertgetid',
    'insertorignore',
    'insertusing',
    'insertorignoreusing',
    'updateorinsert',
    'updatefrom',
    'incrementeach',
    'decrementeach',
    'truncate',
  ];

  /**
   * Throws an exception if the model of this builder is read-only while acting as another user and acting is active.
   *
   * @throws NotEnoughPermissionsException
   *
   * @return void
   */
  protected function throwIfReadonlyWhileActing(): void
  {
    $recordManager = $this->getModel();

    if (
      $recordManager instanceof EloquentRecordManager
      && isset($recordManager->model)
      && $recordManager->model->readonlyWhileUserActingIsActive
      && \Hubleto\Framework\Loader::getGlobalApp()->authProvider()->isActingAs()
    ) {
      throw new NotEnoughPermissionsException(
        'Records of ' . get_class($recordManager->model) . ' can not be changed while acting as another user.'
      );
    }
  }

  /**
   * @inheritDoc
   */
  public function update(array $values)
  {
    $this->throwIfReadonlyWhileActing();
    return parent::update($values);
  }

  /**
   * @inheritDoc
   */
  public function upsert(array $values, $uniqueBy, $update = null)
  {
    $this->throwIfReadonlyWhileActing();
    return parent::upsert($values, $uniqueBy, $update);
  }

  /**
   * @inheritDoc
   */
  public function touch($column = null)
  {
    $this->throwIfReadonlyWhileActing();
    return parent::touch($column);
  }

  /**
   * @inheritDoc
   */
  public function increment($column, $amount = 1, array $extra = [])
  {
    $this->throwIfReadonlyWhileActing();
    return parent::increment($column, $amount, $extra);
  }

  /**
   * @inheritDoc
   */
  public function decrement($column, $amount = 1, array $extra = [])
  {
    $this->throwIfReadonlyWhileActing();
    return parent::decrement($column, $amount, $extra);
  }

  /**
   * @inheritDoc
   */
  public function delete()
  {
    $this->throwIfReadonlyWhileActing();
    return parent::delete();
  }

  /**
   * @inheritDoc
   */
  public function forceDelete()
  {
    $this->throwIfReadonlyWhileActing();
    return parent::forceDelete();
  }

  /**
   * Guards the write methods forwarded to the query builder (see FORWARDED_WRITE_METHODS).
   *
   * @param string $method
   * @param array $parameters
   *
   * @return mixed
   */
  public function __call($method, $parameters)
  {
    if (in_array(strtolower($method), self::FORWARDED_WRITE_METHODS, true)) {
      $this->throwIfReadonlyWhileActing();
    }

    return parent::__call($method, $parameters);
  }

}

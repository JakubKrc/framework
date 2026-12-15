<?php declare(strict_types=1);

namespace Hubleto\Framework\Controllers\Api\Record;

use Exception;

class SaveJunction extends \Hubleto\Framework\Controllers\ApiController
{

  public bool $permittedForAllUsers = true;

  public function renderJson(): array
  {
    try {
      $junctionModel = $this->router()->urlParamAsString('junctionModel');
      $junctionSourceColumn = $this->router()->urlParamAsString('junctionSourceColumn');
      $junctionDestinationColumn = $this->router()->urlParamAsString('junctionDestinationColumn');
      $junctionSourceRecordId = $this->router()->urlParamAsInteger('junctionSourceRecordId');
      $junctionDestinationRecordId = $this->router()->urlParamAsInteger('junctionDestinationRecordId');

      $jModel = $this->getModel($junctionModel);
      $jModel->throwIfModelAppNotPermitted();

      $tmp = $jModel
        ->record
        ->where($junctionSourceColumn, $junctionSourceRecordId)
        ->where($junctionDestinationColumn, $junctionDestinationRecordId)
        ->get()?->toArray()
      ;

      if (is_array($tmp) && count($tmp) == 0) {
        $jModel->record->recordCreate([
          $junctionSourceColumn => $junctionSourceRecordId,
          $junctionDestinationColumn => $junctionDestinationRecordId,
        ]);
      }

      return [
        "status" => "success"
      ];
    } catch (Exception $e) {
      return [
        "status" => "error",
        "message" => $e->getMessage()
      ];
    }

  }
}

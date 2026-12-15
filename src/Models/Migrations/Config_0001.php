<?php

namespace Hubleto\Framework\Models\Migrations;

use Hubleto\Framework\Migration;

class Config_0001 extends Migration
{

  public function upgradeSchema(): void
  {
    $this->dropTable('config');
    $this->createTable('config', [
      'id' => 'int(8) primary key auto_increment',
      'path' => 'varchar(255)',
      'value' => 'text',
    ], ['id'], ['path']);
  }

  public function downgradeSchema(): void
  {
    $this->dropTable('config');
  }

  public function upgradeForeignKeys(): void
  {
    
  }

  public function downgradeForeignKeys(): void
  {
    
  }
}
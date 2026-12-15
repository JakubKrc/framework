<?php

namespace Hubleto\Framework\Models\Migrations;

use Hubleto\Framework\Migration;

class UserRole_0001 extends Migration
{

  public function upgradeSchema(): void
  {
    $this->dropTable('user_roles');
    $this->createTable('user_roles', [
      'id' => 'int(8) primary key auto_increment',
      'name' => 'varchar(255)',
    ], ['id']);
  }

  public function downgradeSchema(): void
  {
    $this->dropTable('user_roles');
  }

  public function upgradeForeignKeys(): void
  {
    
  }

  public function downgradeForeignKeys(): void
  {
    
  }
}
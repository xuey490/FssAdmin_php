<?php

declare(strict_types=1);

namespace App\Dao;

use App\Models\UsedDay;
use Framework\Basic\BaseDao;

class UsedDayDao extends BaseDao
{
    protected function setModel(): string
    {
        return UsedDay::class;
    }
}

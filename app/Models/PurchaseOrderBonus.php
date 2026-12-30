<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Written by the create-order API. It exists only in the store database. */
class PurchaseOrderBonus extends Model
{
    protected $connection = 'sqlsrv';
    protected $table = 'IMS_purchaseOrder_Bouns';
    protected $primaryKey = 'POID';
    public $incrementing = false;
    public $timestamps = false;
    protected $casts = ['isBouns' => 'boolean'];
}

<?php

namespace Tetranyble\Kinship\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class ProtectedRequisition extends Model
{
    protected $table = 'protected_requisitions';

    protected $fillable = ['unit_id', 'requested_by'];

    public $timestamps = false;
}

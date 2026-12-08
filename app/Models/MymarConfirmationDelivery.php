<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class MymarConfirmationDelivery extends Model
{
    protected $fillable = ['source_rdv_id', 'author_id', 'template_id', 'fingerprint', 'state'];
}

<?php

namespace Modules\AiPlatform\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * نموذج لإدارة وكلاء الذكاء الاصطناعي
 */
class AiAgent extends Model
{
    protected $guarded = ['id'];
    protected $appends = ['name'];
    public function getNameAttribute(){return $this->label;}
}

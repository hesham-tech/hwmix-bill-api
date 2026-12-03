<?php
namespace Modules\AiPlatform\Models;
use Illuminate\Database\Eloquent\Model;
class AiPrompt extends Model
{
    protected $guarded=['id'];
    protected $appends=['title','template','version'];
    protected $hidden=['versions','currentArabicVersion'];
    public function currentArabicVersion(){return $this->hasOne(AiPromptVersion::class)->ofMany(['version'=>'max'],fn($query)=>$query->where('locale','ar')->where('is_active',true));}
    public function versions(){return $this->hasMany(AiPromptVersion::class)->orderByDesc('version');}
    public function variables(){return $this->hasMany(AiPromptVariable::class);}
    public function getVersionAttribute(){return $this->current_version;}
    public function getTitleAttribute(){return $this->label;}
    public function getTemplateAttribute(){return $this->currentArabicVersion?->template;}
}

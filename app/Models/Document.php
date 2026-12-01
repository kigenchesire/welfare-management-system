<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A PDF resource shared with every user: constitution, minutes, policies... */
class Document extends Model
{
    public const CATEGORIES = [
        'constitution' => 'Constitution & by-laws',
        'minutes' => 'Minutes',
        'policy' => 'Policies & guidelines',
        'financial' => 'Financial statements',
        'forms' => 'Forms',
        'other' => 'Other',
    ];

    protected $fillable = ['title', 'category', 'description', 'path', 'original_name', 'size', 'uploaded_by'];

    public function uploader() { return $this->belongsTo(User::class, 'uploaded_by'); }

    public function getCategoryLabelAttribute(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst($this->category);
    }

    public function getSizeLabelAttribute(): string
    {
        $kb = $this->size / 1024;

        return $kb >= 1024 ? number_format($kb / 1024, 1).' MB' : number_format(max(1, $kb)).' KB';
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A page in the host's own schema: what its sitemap, llms.txt and Markdown are built from. */
class LabSeoPage extends Model
{
    protected $table = 'lab_seo_pages';

    protected $fillable = ['slug', 'title', 'summary', 'body', 'published', 'updated_on'];

    protected $casts = ['published' => 'boolean'];

    /** @param Builder<LabSeoPage> $query */
    public function scopePublished(Builder $query): void
    {
        $query->where('published', true)->orderBy('id');
    }

    public function path(): string
    {
        return '/lab-seo/guides/'.$this->slug;
    }
}

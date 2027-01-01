<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One picture in every size the channels want. The long random token in its address keeps it from being guessed. */
class Picture extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['sizes' => 'array', 'rights_until' => 'date:Y-m-d'];
    }

    public function path(string $size): string
    {
        return "media/{$this->tenant_id}/{$this->token}/{$size}.jpg";
    }

    public function address(string $size): string
    {
        return rtrim(config('growvia.webhook_base_url') ?: config('app.url'), '/')."/media/{$this->token}/{$size}.jpg";
    }

    /** @return array<string, string> size => address */
    public function addresses(): array
    {
        return array_combine($this->sizes, array_map($this->address(...), $this->sizes));
    }
}

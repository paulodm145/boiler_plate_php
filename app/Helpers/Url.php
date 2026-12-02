<?php

namespace App\Helpers;

use App\Core\Config;

/** URLs absolutas a partir de config('app.url') (links de e-mail, callback OAuth). */
class Url
{
    public static function absolute(string $path): string
    {
        return (string) Config::get('app.url', '') . $path;
    }
}

<?php

namespace App\Controllers;

use App\Core\Config;
use App\Core\View;
use App\Repositories\SettingRepository;

class HomeController
{
    private $settings;

    public function __construct()
    {
        $this->settings = (new SettingRepository())->all();
    }

    public function index(): void
    {
        $appUrl = (string) Config::get('app.url', '');

        View::render('site/home', [
            'title' => $this->settings['site_name'],
            'description' => $this->settings['site_description'],
            'settings' => $this->settings,
            'active' => 'home',
            'canonical' => $appUrl !== '' ? $appUrl . '/' : null,
        ]);
    }
}

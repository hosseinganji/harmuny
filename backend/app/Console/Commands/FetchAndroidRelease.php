<?php

namespace App\Console\Commands;

use App\Services\AndroidRelease;
use Illuminate\Console\Command;

class FetchAndroidRelease extends Command
{
    protected $signature = 'app:fetch-android-release';

    protected $description = 'Check GitHub for a newer Android app and keep a copy of its APK on this server';

    public function handle(AndroidRelease $releases): int
    {
        $version = $releases->refresh();
        $this->info($version ? "Android app $version".($releases->apkPath() ? ' (APK on this server)' : '') : 'No Android release found.');

        return self::SUCCESS;
    }
}

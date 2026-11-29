<?php

namespace MM\Meros\App\Admin\Sections;

use MM\Meros\Contracts\Features\Admin\SettingsSection;

class MerosAPISettings extends SettingsSection {
    protected function configure(): void {
        $this->id('meros-api-settings-section');
        $this->title('API Settings');
        $this->description(
            'Manage the API settings registered by the Meros framework. <a href="' . admin_url('admin.php?page=meros-theme-settings&subpage=api-logs') . '">View API Logs</a>'
        );
    }
}
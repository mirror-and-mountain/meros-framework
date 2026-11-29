<?php

namespace MM\Meros\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \MM\Meros\Contracts\Features\Integrations\Integration connect(string $name)
 * @method static \Illuminate\Support\Collection all(?\MM\Meros\Contracts\Providers\FeatureProvider $provider = null, bool $checkin = true)
 * @method static array|\Illuminate\Support\Collection getMailers(bool $collect = false, bool $ready = false)
 * @method static \MM\Meros\Contracts\Features\Integrations\Interfaces\Mailer getMailer(string $name)
 */
class Integrations extends Facade {
    protected static function getFacadeAccessor() {
        return 'meros.registers.integrations';
    }
}
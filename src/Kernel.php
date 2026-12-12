<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        parent::boot();

        // Stack traces must not carry the arguments of their frames outside of development: the
        // frames of the HTTP kernel hold the Request, so the Authorization header and the password
        // would end up in the logs. A production php.ini sets this, but not every install has one.
        if (!$this->isDebug()) {
            ini_set('zend.exception_ignore_args', '1');
        }

        $timezone = $this->getContainer()->getParameter('timezone');
        if (!is_string($timezone) || '' === $timezone) {
            return;
        }
        try {
            date_default_timezone_set($timezone);
        } catch (\Exception $e) {
            // We don't crash the app, the setting will be flagged as incorrect in the dashboard
        }
    }
}

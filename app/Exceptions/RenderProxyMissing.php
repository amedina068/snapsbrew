<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * A page screenshot needs the render proxy. Without it, the page can show an
 * internal address of the server, so the renderer refuses the screenshot.
 */
class RenderProxyMissing extends ServiceUnavailableHttpException
{
    public function __construct(string $setting)
    {
        parent::__construct(null, "Page screenshots are off, because the render proxy is not configured. The administrator of this instance must set {$setting}.");
    }
}

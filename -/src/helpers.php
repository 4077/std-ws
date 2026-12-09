<?php

/**
 * @return \std\ws\Svc
 */
function ws($channel = 'default', $env = false)
{
    return \std\ws\Svc::getInstance($channel, $env);
}

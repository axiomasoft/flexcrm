<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Presentation;

use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Cookie;

final class CrossSiteCallbackCookie
{
    /** Called by the authenticated SAML ACS or PSP callback after processing the POST. */
    public static function create(Request $request, string $value): Cookie
    {
        if (!$request->isMethod('POST') || !$request->routeIs('saml.acs', 'psp.payment.callback')) {
            throw new LogicException('Cross-site callback cookies require a designated POST route.');
        }

        return Cookie::create('__Secure-flexcrm_callback', $value, time() + 300, $request->getPathInfo(),
            secure: true, httpOnly: true, sameSite: Cookie::SAMESITE_NONE);
    }
}

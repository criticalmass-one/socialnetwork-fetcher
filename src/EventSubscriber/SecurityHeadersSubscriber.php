<?php declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Security headers for everything the application renders. Public group pages
 * (/p/…) may be embedded by other sites, all other pages may not.
 *
 * The full content policy only reports for now. It has to allow inline scripts
 * and styles as well as data: modules, which is how the import map loads CSS.
 */
class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    private const string CSP = "base-uri 'self'; object-src 'none'";

    private const string CSP_REPORT_ONLY = "default-src 'self'; script-src 'self' 'unsafe-inline' data:; "
        . "style-src 'self' 'unsafe-inline'; img-src 'self' data:; form-action 'self'; base-uri 'self'; object-src 'none'";

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onKernelResponse', -10]];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $csp = self::CSP;
        $headers = $event->getResponse()->headers;

        if (!str_starts_with($event->getRequest()->getPathInfo(), '/p/')) {
            $csp .= "; frame-ancestors 'none'";
            $headers->set('X-Frame-Options', 'DENY');
        }

        $headers->set('Content-Security-Policy', $csp);
        $headers->set('Content-Security-Policy-Report-Only', self::CSP_REPORT_ONLY);
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'same-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
    }
}

<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Serving;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\NoConfigurationException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;

/**
 * Whether the host application routes a path itself, so a file only the
 * origin marker names must not shadow it ({@see ServedSet}).
 *
 * Asked twice. The refresh asks without a request, to leave such a path out of
 * what it pulls, lists and links; that answer is best effort, because a
 * console or worker has no request: a route bound to a host or a request
 * condition can be missed, and a route a later deploy adds is not seen until
 * the next refresh. {@see Router} asks again with the request it is about to
 * answer, which is the answer that counts.
 *
 * Without symfony/routing (no ``router`` service) nothing is claimed.
 */
final class HostRoutes
{
    public function __construct(
        private readonly ?UrlMatcherInterface $matcher = null,
    ) {
    }

    /**
     * @param string       $path    apex-relative, no leading slash
     * @param Request|null $request the request being answered, when there is one
     */
    public function claims(string $path, ?Request $request = null): bool
    {
        if (null === $this->matcher) {
            return false;
        }

        // At Router's priority RouterListener has not yet set the context from
        // this request, and the context object is shared with it: fill it in
        // for this match and put every field back after.
        $context = $this->matcher->getContext();
        $saved = clone $context;
        try {
            if (null === $request) {
                $this->matcher->match('/'.$path);
            } else {
                $context->fromRequest($request);
                $this->matcher instanceof RequestMatcherInterface
                    ? $this->matcher->matchRequest($request)
                    : $this->matcher->match('/'.$path);
            }
        } catch (ResourceNotFoundException|NoConfigurationException) {
            return false;
        } catch (\Throwable) {
            // A route for another method, or one that cannot be evaluated:
            // refuse rather than risk shadowing a page.
            return true;
        } finally {
            if (null !== $request) {
                $context->setBaseUrl($saved->getBaseUrl())
                    ->setPathInfo($saved->getPathInfo())
                    ->setMethod($saved->getMethod())
                    ->setHost($saved->getHost())
                    ->setScheme($saved->getScheme())
                    ->setHttpPort($saved->getHttpPort())
                    ->setHttpsPort($saved->getHttpsPort())
                    ->setQueryString($saved->getQueryString());
            }
        }

        return true;
    }
}

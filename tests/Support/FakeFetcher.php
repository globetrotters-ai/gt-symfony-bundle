<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Tests\Support;

use Globetrotters\AiPresenceBundle\Client\FetcherInterface;
use Globetrotters\AiPresenceBundle\Client\FetchResult;

/**
 * In-memory fetcher keyed by URL suffix, ported from the WP plugin's test
 * double. Records every requested URL for assertions.
 */
final class FakeFetcher implements FetcherInterface
{
    /** @var array<string, FetchResult> */
    private array $responses = [];

    private FetchResult $fallback;

    /** @var list<string> */
    public array $requested = [];

    public function __construct()
    {
        $this->fallback = FetchResult::http(404, '');
    }

    public function on(string $suffix, FetchResult $result): self
    {
        $this->responses[$suffix] = $result;

        return $this;
    }

    /** @var array<string, \Closure(): void> */
    private array $after = [];

    /**
     * Run ``$effect`` once, right after the next request ending in ``$suffix``
     * is answered: a publish landing mid-pull, say.
     *
     * @param \Closure(): void $effect
     */
    public function after(string $suffix, \Closure $effect): self
    {
        $this->after[$suffix] = $effect;

        return $this;
    }

    public function fallback(FetchResult $result): self
    {
        $this->fallback = $result;

        return $this;
    }

    public function fetch(string $url): FetchResult
    {
        $this->requested[] = $url;

        $answer = $this->fallback;
        foreach ($this->responses as $suffix => $result) {
            if (str_ends_with($url, $suffix)) {
                $answer = $result;
                break;
            }
        }
        foreach ($this->after as $suffix => $effect) {
            if (str_ends_with($url, $suffix)) {
                unset($this->after[$suffix]);
                $effect();
            }
        }

        return $answer;
    }
}

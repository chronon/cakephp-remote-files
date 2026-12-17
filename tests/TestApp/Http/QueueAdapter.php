<?php
declare(strict_types=1);

namespace RemoteFiles\Test\TestApp\Http;

use Cake\Http\Client\AdapterInterface;
use Cake\Http\Client\Response;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Answers requests from a queue of responses or exceptions, recording each request.
 */
class QueueAdapter implements AdapterInterface
{
    /**
     * @var list<\Psr\Http\Message\RequestInterface>
     */
    public array $requests = [];

    /**
     * @param list<\Cake\Http\Client\Response|\Throwable> $queue Responses or exceptions, in order
     */
    public function __construct(protected array $queue = [])
    {
    }

    /**
     * @inheritDoc
     */
    public function send(RequestInterface $request, array $options): array
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue) ?? new Response([], '');
        if ($next instanceof Throwable) {
            throw $next;
        }

        return [$next];
    }
}

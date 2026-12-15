<?php

declare(strict_types=1);

namespace App\Command;

use App\Docker\Gateway;
use App\Security\TokenSigner;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Runs as the "events" service: follows the review container events of the Docker gateway and
 * publishes them to the Mercure hub of the dashboard, which pushes them to every open dashboard.
 *
 * The gateway ends its stream after 5 minutes, this command reconnects (with a growing pause on
 * errors). Events may have been missed meanwhile, so every (re)connect publishes a "resync",
 * telling the pages to reload.
 */
#[AsCommand('app:publish-events', 'Publishes Docker container events of review environments to the Mercure hub')]
final class PublishEventsCommand extends Command
{
    public const string TOPIC = 'environments';
    private const string ISSUER = 'review-events';

    private int $failures = 0;

    public function __construct(
        private readonly Gateway $gateway,
        #[Target('mercure.client')] private readonly HttpClientInterface $hub,
        #[Autowire(env: 'MERCURE_PUBLISHER_JWT_KEY')] private readonly string $publisherKey,
        #[Autowire(env: 'MERCURE_URL')] private readonly string $hubUrl,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, 'Follow one event stream and exit when it ends (debugging, tests)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (\strlen($this->publisherKey) < 32) {
            $output->writeln('<error>MERCURE_PUBLISHER_JWT_KEY is missing or shorter than 32 characters – run ./install.sh.</error>');

            return Command::FAILURE;
        }

        for (;;) {
            try {
                $this->follow($output);
                $this->failures = 0;
                if ($input->getOption('once')) {
                    return Command::SUCCESS;
                }
            } catch (ExceptionInterface|\JsonException|\RuntimeException $e) {
                if ($input->getOption('once')) {
                    $output->writeln('<error>'.$e->getMessage().'</error>');

                    return Command::FAILURE;
                }
                ++$this->failures;
                $this->logger->warning('Event stream interrupted: {message}', ['message' => $e->getMessage()]);
                $output->writeln(\sprintf('<comment>%s Event stream interrupted: %s</comment>', date('c'), $e->getMessage()));
                sleep(min(30, 2 ** min($this->failures, 5)));
            }
        }
    }

    private function follow(OutputInterface $output): void
    {
        $stream = $this->gateway->eventStream();
        if (200 !== $stream->getStatusCode()) {
            throw new \RuntimeException('Gateway answered HTTP '.$stream->getStatusCode().': '.$stream->getContent(false));
        }

        $buffer = '';
        foreach ($this->gateway->chunks($stream) as $chunk) {
            $buffer .= $chunk;
            while (false !== ($pos = strpos($buffer, "\n"))) {
                $line = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 1);
                $message = json_decode($line, true, 16, \JSON_THROW_ON_ERROR);

                if (isset($message['ready'])) {
                    // Connected (again): events may have been missed meanwhile
                    $this->publish(['type' => 'resync', 'time' => (int) (microtime(true) * 1e9)]);
                } elseif (isset($message['event'])) {
                    $this->publish(['type' => 'container', ...$message['event']]);
                    if ($output->isVerbose()) {
                        $output->writeln(\sprintf('%s %s %s', date('c'), $message['event']['action'], $message['event']['container']));
                    }
                } elseif (isset($message['end']) && 'time limit' !== $message['end']) {
                    throw new \RuntimeException('Gateway ended the event stream: '.$message['end']);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $update
     */
    private function publish(array $update): void
    {
        $response = $this->hub->request('POST', '', [
            'auth_bearer' => $this->publisherToken(),
            'body' => ['topic' => self::TOPIC, 'data' => json_encode($update, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)],
        ]);
        if (200 !== $response->getStatusCode()) {
            throw new \RuntimeException('Mercure hub answered HTTP '.$response->getStatusCode().': '.$response->getContent(false));
        }
    }

    /**
     * Access token as the hub expects it (RFC 9068 JWT with RFC 9396 authorization_details, the
     * format of `frankenphp mercure-token`): may publish to the "environments" topic only.
     */
    private function publisherToken(): string
    {
        $now = time();
        $uuid = static fn (): string => 'urn:uuid:'.vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));

        return TokenSigner::jwt([
            'iss' => self::ISSUER,
            'aud' => $this->hubUrl,
            'sub' => 'review-events',
            'client_id' => self::ISSUER,
            'jti' => $uuid(),
            'iat' => $now,
            'exp' => $now + 60,
            'authorization_details' => [[
                'type' => 'https://mercure.rocks/authorization-detail',
                'actions' => ['publish'],
                'topics' => [['match' => self::TOPIC]],
            ]],
        ], $this->publisherKey, 'at+jwt');
    }
}

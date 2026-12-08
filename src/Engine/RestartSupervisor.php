<?php

declare(strict_types=1);

namespace DockerHandler\Engine;

final class RestartSupervisor
{
    private bool $running = false;

    public function __construct(
        public readonly ServiceManager $services,
        public readonly ComposeConfig $config,
        public readonly StateManager $state,
    ) {
    }

    public function start(): void
    {
        $this->running = true;
    }

    public function stop(): void
    {
        $this->running = false;
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * One supervision pass. The caller controls the sleep interval.
     */
    public function tick(): void
    {
        foreach ($this->config->services as $name => $service) {
            $policy = $service['restart'] ?? 'no';
            if (in_array($policy, ['no', 'never'], true)) {
                continue;
            }

            $pid = $this->state->getPid((string) $name);
            if ($pid !== null) {
                continue;
            }

            $state = $this->state->getServiceState((string) $name);
            if (($state['status'] ?? null) !== 'running') {
                continue;
            }

            $lastExit = $this->state->getLastExitCode((string) $name);
            if ($policy === 'on-failure' && $lastExit === 0) {
                $this->state->setServiceState((string) $name, ['status' => 'stopped']);
                continue;
            }
            if (!in_array($policy, ['always', 'unless-stopped', 'on-failure'], true)) {
                continue;
            }

            EngineRuntime::info("Auto-restarting: {$name}");
            $this->state->clearLastExitCode((string) $name);
            $this->services->start((string) $name, true);
        }
    }

    public function run(float $interval = 5.0): void
    {
        $this->start();
        while ($this->running) {
            usleep((int) ($interval * 1_000_000));
            $this->tick();
        }
    }
}

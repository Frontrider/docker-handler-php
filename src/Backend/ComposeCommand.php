<?php

declare(strict_types=1);

namespace DockerHandler\Backend;

use DockerHandler\Project\Project;

final class ComposeCommand
{
    /**
     * Options that belong before the compose subcommand.
     *
     * @return list<string>
     */
    public static function composeGlobalArgs(Project $project): array
    {
        $args = [];
        foreach ($project->composeFiles() as $composeFile) {
            $args[] = '-f';
            $args[] = $composeFile;
        }
        $args[] = '--project-directory';
        $args[] = $project->directory;
        if ($project->projectName !== null) {
            $args[] = '--project-name';
            $args[] = $project->projectName;
        }
        if ($project->envFile !== null) {
            $args[] = '--env-file';
            $args[] = $project->envFile;
        }
        return $args;
    }

    /**
     * @return list<string>
     */
    public static function buildUpArgv(Project $project, UpOptions $options): array
    {
        $args = ['up'];
        if (!$options->attach) {
            $args[] = '-d';
        }
        if ($options->build) {
            $args[] = '--build';
        }
        if ($options->forceRecreate) {
            $args[] = '--force-recreate';
        }
        if ($options->removeOrphans) {
            $args[] = '--remove-orphans';
        }
        if ($options->wait) {
            $args[] = '--wait';
        }
        if ($options->waitTimeout !== null) {
            $args[] = '--wait-timeout';
            $args[] = (string) $options->waitTimeout;
        }
        foreach ($options->services as $service) {
            $args[] = $service;
        }
        foreach ($options->extra as $item) {
            $args[] = $item;
        }
        return $args;
    }

    /**
     * @return list<string>
     */
    public static function buildDownArgv(Project $project, DownOptions $options): array
    {
        $args = ['down'];
        if ($options->volumes) {
            $args[] = '--volumes';
        }
        if ($options->removeOrphans) {
            $args[] = '--remove-orphans';
        }
        if ($options->rmi !== null && $options->rmi !== '') {
            $args[] = '--rmi';
            $args[] = $options->rmi;
        }
        if ($options->timeout !== null) {
            $args[] = '--timeout';
            $args[] = (string) $options->timeout;
        }
        foreach ($options->extra as $item) {
            $args[] = $item;
        }
        return $args;
    }
}

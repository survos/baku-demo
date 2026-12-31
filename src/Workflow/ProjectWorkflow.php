<?php

declare(strict_types=1);

namespace App\Workflow;

/**
 * Places and transitions of the "project" state machine, defined in config/packages/workflow.yaml.
 *
 * new -> fetch -> fetched -> read -> read; any failure -> failed; a failed or read project can be fetched again.
 * Later steps (render stills, transcribe the dialogue for timed text) are new places and transitions after "read".
 */
final class ProjectWorkflow
{
    public const NAME = 'project';

    public const NEW = 'new';
    public const FETCHED = 'fetched';
    public const READ = 'read';
    public const FAILED = 'failed';

    public const FETCH = 'fetch';
    public const READ_FILES = 'read_files';
    public const FAIL = 'fail';
}

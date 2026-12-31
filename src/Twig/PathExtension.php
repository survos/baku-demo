<?php

declare(strict_types=1);

namespace App\Twig;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Attribute\AsTwigFilter;

/** `path|short_path`: a path under the project shown relative to it, and the home folder as ~. */
final readonly class PathExtension
{
    public function __construct(#[Autowire('%kernel.project_dir%')] private string $projectDir)
    {
    }

    #[AsTwigFilter('short_path')]
    public function shortPath(?string $path): string
    {
        if (null === $path || '' === $path) {
            return '';
        }
        if (str_starts_with($path, $this->projectDir.'/')) {
            return substr($path, \strlen($this->projectDir) + 1);
        }
        $home = (string) (getenv('HOME') ?: '');

        return '' !== $home && str_starts_with($path, $home.'/') ? '~'.substr($path, \strlen($home)) : $path;
    }
}

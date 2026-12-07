<?php

// c'est moi !

namespace App\EventListener;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Finder\Finder;

#[When(env: 'dev')] // active under dev env only
final class MakerFileHeaderListener
{
    // Header author [MODIFY]
    private const AUTHOR = 'ThisIsMyName';

    // Marker used to detect an already existing header (avoids duplicates)
    private const HEADER_MARKER = '@author';

    // Project folders to watch (from root)
    private const WATCHED_DIRECTORIES = ['src', 'tests', 'migrations'];

    // Concerned commands, checked through prefix
    private const WATCHED_COMMANDS = [
        'make:',
        'doctrine:migrations:diff',
        'doctrine:migrations:generate',
    ];

    // Extra class suffixes to strip when guessing the "function", per folder.
    // By default the suffix is the folder name (Controller/ApiController => Api).
    // Add your own conventions here.
    private const EXTRA_SUFFIXES = [
        'Form' => 'Type',             // ProductType => Product
        'Security' => 'Authenticator', // LoginAuthenticator => Login
    ];

    private ?array $snapshot = null;

    public function __construct(
        // Inject project root
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    // Triggered before each console command execution
    // If the command is watched, memorize existing PHP files
    #[AsEventListener(event: ConsoleEvents::COMMAND)]
    public function onCommand(ConsoleCommandEvent $event): void
    {
        if (!$this->isWatched($event->getCommand()?->getName())) {
            return; // Do nothing
        }

        $this->snapshot = $this->listPhpFiles();
    }

    // Triggered after the command run
    // Compare with the previous snapshot to find newly created file(s)
    #[AsEventListener(event: ConsoleEvents::TERMINATE)]
    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        if (null === $this->snapshot) {
            return; // Command not watched, no snapshot taken
        }

        // Files that exist now but did not exist in the snapshot
        $newFiles = array_diff($this->listPhpFiles(), $this->snapshot);
        $this->snapshot = null; // Reset for the next command

        foreach ($newFiles as $file) {
            $this->addHeader($file);
        }
    }

    // Does the command name match one of the watched prefixes?
    private function isWatched(?string $commandName): bool
    {
        if (null === $commandName) {
            return false;
        }

        foreach (self::WATCHED_COMMANDS as $prefix) {
            if (str_starts_with($commandName, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function listPhpFiles(): array
    {
        // Absolute paths, only keeping existing folders
        $directories = array_filter(
            array_map(fn (string $d) => $this->projectDir.'/'.$d, self::WATCHED_DIRECTORIES),
            'is_dir'
        );

        // throws an exception on an empty list
        if ([] === $directories) {
            return [];
        }

        $files = [];
        foreach ((new Finder())->files()->in($directories)->name('*.php') as $file) {
            $files[] = $file->getRealPath();
        }

        return $files;
    }

    // Add the header just under the <?php tag
    private function addHeader(string $path): void
    {
        $content = file_get_contents($path);

        // Ignore the file if unreadable, not a PHP file, or already has the header
        if (false === $content || !str_starts_with($content, '<?php') || str_contains($content, self::HEADER_MARKER)) {
            return;
        }

        [$type, $function] = $this->guessTypeAndFunction($path);

        // Header text [MODIFY]
        $comment = sprintf(
            "/**\n * @author   %s\n * @date     %s\n * @type     %s\n * @function %s\n */\n",
            self::AUTHOR,
            (new \DateTimeImmutable())->format('d/m/Y'),
            $type,
            $function
        );

        // Callback avoids "$" or "\" in the header being read as regex references
        $newContent = preg_replace_callback(
            '/^<\?php\R/',
            static fn () => "<?php\n\n".$comment,
            $content,
            1
        );

        if (null !== $newContent) {
            file_put_contents($path, $newContent);
        }
    }

    private function guessTypeAndFunction(string $path): array
    {
        $className = pathinfo($path, PATHINFO_FILENAME);

        // Path relative to project root, e.g. "src/Controller/Admin/ApiController.php"
        $relative = ltrim(str_replace('\\', '/', substr($path, strlen($this->projectDir))), '/');
        $segments = explode('/', $relative);
        $root = $segments[0] ?? '';

        // Folders outside src/ define the type directly
        if ('tests' === $root) {
            return ['test', $this->stripSuffix($className, 'Test')];
        }

        if ('migrations' === $root) {
            return ['migration', $className];
        }

        // In src/, the first sub-folder defines the type (Controller, Entity...)
        // A file directly in src/ (e.g. Kernel.php) has no sub-folder
        if (count($segments) < 3) {
            return ['class', $className];
        }

        $folder = $segments[1];

        // "EventListener" => "event listener"
        $type = strtolower(trim((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $folder)));

        // Strip the folder name (ApiController => Api), or a custom suffix if defined
        $suffix = self::EXTRA_SUFFIXES[$folder] ?? $folder;

        return [$type, $this->stripSuffix($className, $suffix)];
    }

    // Remove a suffix from a class name, keeping the name if nothing would remain
    private function stripSuffix(string $className, string $suffix): string
    {
        if (str_ends_with($className, $suffix) && $className !== $suffix) {
            return substr($className, 0, -strlen($suffix));
        }

        return $className;
    }
}

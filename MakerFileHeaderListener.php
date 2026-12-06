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
    // Project folder checking (from root)
    private const WATCHED_DIRECTORIES = ['src', 'tests', 'migrations'];

    // Concerned commands, checking through prefix
    private const WATCHED_COMMANDS = [
        'make:',
        'doctrine:migrations:diff',
        'doctrine:migrations:generate',
    ];

    /**
     * Liste des fichiers PHP existants avant la commande.
     * null = aucune commande surveillée en cours.
     *
     * @var string[]|null
     */

    // Listing existing PHP files before cmd execution
    // null => currently checking no commands
    private ?array $snapshot = null;

    public function __construct(
        // Inject project root
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * Déclenché AVANT l'exécution de chaque commande console.
     * Si la commande est surveillée, on mémorise les fichiers PHP existants.
     */

    // Triggered before each console command execution
    // If command is watched, memorize existing PHP files
    #[AsEventListener(event: ConsoleEvents::COMMAND)]
    public function onCommand(ConsoleCommandEvent $event): void
    {
        if (!$this->isWatched($event->getCommand()?->getName())) {
            return; // Do nothing
        }

        $this->snapshot = $this->listPhpFiles();
    }

    // Triggered after cmd run
    // compare with previous snapshot before finding new created file(s)
    #[AsEventListener(event: ConsoleEvents::TERMINATE)]
    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        if (null === $this->snapshot) {
            return; // cmd not watched, no new snapshot
        }

        // File(s) are existing but was/were existing before the snapshot
        $newFiles = array_diff($this->listPhpFiles(), $this->snapshot);
        $this->snapshot = null; //

        foreach ($newFiles as $file) {
            $this->addHeader($file);
        }
    }

    // Cmd == pre-determined prefix ?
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

    // return absolute path of every PHP files from watched folders
    private function listPhpFiles(): array
    {
        // Absolute path, only keeping existing folders
        $directories = array_filter(
            array_map(fn (string $d) => $this->projectDir.'/'.$d, self::WATCHED_DIRECTORIES),
            'is_dir'
        );

        // exception if empty list
        if ([] === $directories) {
            return [];
        }

        // get file path
        $files = [];
        foreach ((new Finder())->files()->in($directories)->name('*.php') as $file) {
            $files[] = $file->getRealPath();
        }

        return $files;
    }

    // add header to the php file
    private function addHeader(string $path): void
    {
        $content = file_get_contents($path);

        // ignore file if isn't a PHP file or already have the header
        if (false === $content || !str_starts_with($content, '<?php') || str_contains($content, 'write')) {
            return;
        }

        // header text [MODIFY]
        $comment = "// write down something random here \n";

        $newContent = preg_replace('/^<\?php\R/', "<?php\n\n".$comment, $content, 1);

        if (null !== $newContent) {
            file_put_contents($path, $newContent);
        }
    }
}

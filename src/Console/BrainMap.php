<?php

declare(strict_types=1);

namespace Brain\Console;

use Brain\Action;
use Brain\Attributes\OnQueue;
use Brain\Attributes\Sensitive;
use Brain\Process;
use Brain\Query;
use Brain\Task;
use Brain\Workflow;
use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use phpDocumentor\Reflection\DocBlock\Tag;
use phpDocumentor\Reflection\DocBlock\Tags\Property;
use phpDocumentor\Reflection\DocBlock\Tags\PropertyRead;
use phpDocumentor\Reflection\DocBlockFactory;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionType;
use SplFileInfo;
use Throwable;

/**
 * Class BrainMap
 *
 * This class is responsible for mapping and managing the domains, processes, tasks,
 * and queries within the Brain application. It loads metadata for each domain
 * directory under the `Brain` namespace and provides methods to retrieve these details.
 *
 * The `BrainMap` class involves scanning directories, reflecting on PHP class files,
 * and extracting relevant metadata using PHP Reflection API alongside custom logic.
 *
 * Responsibilities:
 * - Load and map domain directories.
 * - Fetch metadata for processes, tasks, and queries within each domain.
 * - Utilize reflection to analyze PHP class structure and properties.
 *
 * Properties:
 * - `map`: An array containing mappings of loaded domains with their metadata.
 *
 * Methods:
 * - `load()`: Loads all available domains and their respective components into the `map` property.
 * - `getProcessesTasks(ReflectionClass $process)`: Retrieves tasks associated with a specific process.
 * - `loadProcessesFor(string $domainPath)`: Retrieves process metadata for a given domain path.
 * - `loadTasksFor(string $domainPath)`: Retrieves task metadata for a given domain path.
 * - `loadQueriesFor(string $domainPath)`: Retrieves query metadata for a given domain path.
 * - `getTask(SplFileInfo|string $task)`: Extracts metadata for a specific task.
 * - `getPropertiesFor(ReflectionClass $reflection)`: Extracts properties metadata for a given class through docblock parsing.
 * - `getReflectionClass(SplFileInfo|string $value)`: Creates and returns a ReflectionClass instance for a given file or class.
 * - `getClassFullNameFromFile(string $filePath)`: Retrieves the fully qualified class name from a file.
 */
class BrainMap
{
    /**
     * Where the final map will store
     */
    public ?Collection $map = null;

    /**
     * Constructs a new instance of the BrainMap class and initializes the loaded domains.
     *
     * Upon construction, the class automatically invokes the `loadDomains` method
     * to populate the `$domains` property with metadata for each domain in the application.
     */
    public function __construct()
    {
        $directories = $this->getRootDirectories();
        $this->map = $this->getMap($directories);
    }

    /** Build the full brain map collection from the given directories. */
    public function getMap(array $directories): Collection
    {

        if (config('brain.use_domains', false) === false) {
            return collect($directories)
                ->flatMap(fn ($value): array => [basename((string) $value) => $value])
                ->map(fn (string $domainPath): array => [
                    'path' => $domainPath,
                    'workflows' => $this->loadWorkflowsFor($domainPath),
                    'actions' => $this->loadActionsFor($domainPath),
                    'processes' => $this->loadProcessesFor($domainPath),
                    'tasks' => $this->loadTasksFor($domainPath),
                    'queries' => $this->loadQueriesFor($domainPath),
                ]);
        }

        return collect($directories)
            ->flatMap(fn ($value): array => [basename((string) $value) => $value])
            ->map(fn (string $domainPath, $domain): array => [
                'domain' => $domain,
                'path' => $domainPath,
                'workflows' => $this->loadWorkflowsFor($domainPath),
                'actions' => $this->loadActionsFor($domainPath),
                'processes' => $this->loadProcessesFor($domainPath),
                'tasks' => $this->loadTasksFor($domainPath),
                'queries' => $this->loadQueriesFor($domainPath),
            ]);
    }

    /** Resolve the root directories to scan based on configuration. */
    public function getRootDirectories(): array
    {
        $root = config('brain.root');
        $dir = str_starts_with((string) $root, '/') ? $root : app_path($root);

        if (! is_dir($dir)) {
            throw new Exception('Brain directory not found');
        }

        if (config('brain.use_domains', false) === false) {
            return [$dir];
        }

        return File::directories($dir);
    }

    /**
     * Retrieves and processes the tasks associated with a given process.
     *
     * This method uses reflection to access the 'tasks' property of the provided
     * process class, initializes the process with an empty array, and retrieves
     * the tasks. Each task is then processed using the `getTask` method, filtered
     * for non-empty results, and returned as an array.
     *
     * @param  ReflectionClass  $process  The reflection class instance representing the process.
     * @return array An array of processed tasks.
     */
    private function getProcessesTasks(ReflectionClass $process): array
    {
        return collect($process->getProperty('tasks')->getValue(new $process->name([])))
            ->map(fn (string $task): array => $this->getTask($task))
            ->filter()
            ->values()
            ->toArray();
    }

    /**
     * Retrieves the array of all loaded domains with their associated metadata.
     *
     * Each domain includes information about its processes, tasks, and queries.
     *
     * @return array Returns an associative array where each key is the domain name,
     *               and the value is an array containing:
     *               - `domain`: The domain name.
     *               - `path`: The path to the domain directory.
     *               - `processes`: An array of process metadata, such as name, chain, and tasks.
     *               - `tasks`: An array of task metadata, including task properties and queue status.
     *               - `queries`: An array of query metadata with class properties.
     */
    private function loadProcessesFor(string $domainPath): array
    {
        $path = $domainPath.DIRECTORY_SEPARATOR.'Processes';

        if (! is_dir($path)) {
            return [];
        }

        return collect(File::allFiles($path))
            ->filter(fn (SplFileInfo $file): bool => $this->isClassFile($file))
            ->filter(fn (SplFileInfo $file): bool => $this->extendsBrainBase($file, Process::class))
            ->values()
            ->map(function (SplFileInfo $value): array {
                $reflection = $this->getReflectionClass($value);
                $hasChainProperty = $reflection->hasProperty('chain');
                $chainProperty = $hasChainProperty ? $reflection->getProperty('chain') : null;
                $chainValue = $chainProperty->getValue(new $reflection->name([]));
                $group = $value->getRelativePath();
                $value = $value->getPathname();

                $onQueueAttr = $reflection->getAttributes(OnQueue::class);
                $queueName = $onQueueAttr !== [] ? $onQueueAttr[0]->newInstance()->queue : null;

                return [
                    'name' => basename($value, '.php'),
                    'fullName' => $reflection->name,
                    'chain' => $chainValue,
                    'onQueue' => $queueName,
                    'group' => $group !== '' ? $group : null,
                    'properties' => $this->getPropertiesFor($reflection),
                    'tasks' => $this->getProcessesTasks($reflection),
                ];
            })
            ->toArray();
    }

    /**
     * Loads tasks for a specific domain path.
     *
     * This method scans the directory named `Tasks` under the given domain path
     * and retrieves metadata information about each task file. It uses reflection
     * to parse the class details and gathers properties, queue implementation, and
     * class names.
     *
     * @param  string  $domainPath  The absolute path to the domain directory.
     * @return array Returns an array of associative arrays. Each entry contains:
     *               - `name`: The short class name of the task.
     *               - `fullName`: The fully qualified class name.
     *               - `queue`: Whether the class implements the `ShouldQueue` interface (boolean).
     *               - `properties`: A list of properties metadata for the class, if available.
     */
    private function loadTasksFor(string $domainPath): array
    {
        $path = $domainPath.DIRECTORY_SEPARATOR.'Tasks';

        if (! is_dir($path)) {
            return [];
        }

        return collect(File::allFiles($path))
            ->filter(fn (SplFileInfo $file): bool => $this->isClassFile($file))
            ->filter(fn (SplFileInfo $file): bool => $this->extendsBrainBase($file, Task::class))
            ->values()
            ->map(fn (SplFileInfo $task): array => $this->getTask($task, $task->getRelativePath()))
            ->toArray();
    }

    /**
     * Retrieves task details from the given file.
     *
     * @param  SplFileInfo|string  $task  The file containing the task class.
     * @return array An associative array containing:
     *               - 'name': The short name of the class.
     *               - 'fullName': The fully qualified name of the class.
     *               - 'queue': A boolean indicating if the class implements the ShouldQueue interface.
     *               - 'properties': An array of properties for the class.
     */
    private function getTask(SplFileInfo|string $task, string $relativePath = ''): array
    {
        $reflection = $this->getReflectionClass($task);
        $isProcess = $reflection->isSubclassOf(Process::class);
        $isWorkflow = $reflection->isSubclassOf(Workflow::class);

        $onQueueAttr = $reflection->getAttributes(OnQueue::class);
        $queueName = $onQueueAttr !== [] ? $onQueueAttr[0]->newInstance()->queue : null;

        if ($isWorkflow) {
            $type = 'workflow';
        } elseif ($isProcess) {
            $type = 'process';
        } else {
            $type = 'task';
        }

        $data = [
            'name' => $reflection->getShortName(),
            'fullName' => $reflection->name,
            'queue' => $reflection->implementsInterface(ShouldQueue::class),
            'onQueue' => $queueName,
            'type' => $type,
            'group' => $relativePath !== '' ? $relativePath : null,
            'properties' => $this->getPropertiesFor($reflection),
        ];

        if ($isProcess) {
            $data['tasks'] = $this->getProcessesTasks($reflection);
        }

        if ($isWorkflow) {
            $data['tasks'] = $this->getWorkflowActions($reflection);
        }

        return $data;
    }

    private function getAction(SplFileInfo|string $action, string $relativePath = ''): array
    {
        $reflection = $this->getReflectionClass($action);
        $isWorkflow = $reflection->isSubclassOf(Workflow::class);

        $onQueueAttr = $reflection->getAttributes(OnQueue::class);
        $queueName = $onQueueAttr !== [] ? $onQueueAttr[0]->newInstance()->queue : null;

        $data = [
            'name' => $reflection->getShortName(),
            'fullName' => $reflection->name,
            'queue' => $reflection->implementsInterface(ShouldQueue::class),
            'onQueue' => $queueName,
            'type' => $isWorkflow ? 'workflow' : 'action',
            'group' => $relativePath !== '' ? $relativePath : null,
            'properties' => $this->getPropertiesFor($reflection),
        ];

        if ($isWorkflow) {
            $data['tasks'] = $this->getWorkflowActions($reflection);
        }

        return $data;
    }

    private function loadWorkflowsFor(string $domainPath): array
    {
        $path = $domainPath.DIRECTORY_SEPARATOR.'Workflows';

        if (! is_dir($path)) {
            return [];
        }

        return collect(File::allFiles($path))
            ->filter(fn (SplFileInfo $file): bool => $this->isClassFile($file))
            ->filter(fn (SplFileInfo $file): bool => $this->extendsBrainBase($file, Workflow::class))
            ->values()
            ->map(function (SplFileInfo $value): array {
                $reflection = $this->getReflectionClass($value);
                $hasChainProperty = $reflection->hasProperty('chain');
                $chainProperty = $hasChainProperty ? $reflection->getProperty('chain') : null;
                $chainValue = $chainProperty->getValue(new $reflection->name([]));
                $group = $value->getRelativePath();
                $value = $value->getPathname();

                $onQueueAttr = $reflection->getAttributes(OnQueue::class);
                $queueName = $onQueueAttr !== [] ? $onQueueAttr[0]->newInstance()->queue : null;

                return [
                    'name' => basename($value, '.php'),
                    'fullName' => $reflection->name,
                    'chain' => $chainValue,
                    'onQueue' => $queueName,
                    'group' => $group !== '' ? $group : null,
                    'properties' => $this->getPropertiesFor($reflection),
                    'tasks' => $this->getWorkflowActions($reflection),
                ];
            })
            ->toArray();
    }

    private function loadActionsFor(string $domainPath): array
    {
        $path = $domainPath.DIRECTORY_SEPARATOR.'Actions';

        if (! is_dir($path)) {
            return [];
        }

        return collect(File::allFiles($path))
            ->filter(fn (SplFileInfo $file): bool => $this->isClassFile($file))
            ->filter(fn (SplFileInfo $file): bool => $this->extendsBrainBase($file, Action::class))
            ->values()
            ->map(fn (SplFileInfo $action): array => $this->getAction($action, $action->getRelativePath()))
            ->toArray();
    }

    private function getWorkflowActions(ReflectionClass $workflow): array
    {
        return collect($workflow->getProperty('actions')->getValue(new $workflow->name([])))
            ->map(fn (string $action): array => $this->getAction($action))
            ->filter()
            ->values()
            ->toArray();
    }

    /**
     * Retrieves an array of property metadata derived from the docblock of the given class.
     *
     * @param  ReflectionClass  $reflection  The reflection class instance for which properties need to be extracted.
     * @return array|null Returns an array containing property metadata, or null if the docblock is invalid or unavailable.
     */
    private function getPropertiesFor(ReflectionClass $reflection): ?array
    {
        $docBlockFactory = DocBlockFactory::createInstance();
        $docBlock = $reflection->getDocComment();

        if (is_bool($docBlock)) {
            return [];
        }

        $sensitiveAttr = $reflection->getAttributes(Sensitive::class);
        $sensitiveKeys = $sensitiveAttr !== [] ? $sensitiveAttr[0]->newInstance()->keys : [];

        $classDocBlock = $docBlockFactory->create($docBlock);

        return collect($classDocBlock->getTags())
            ->map(function (Tag $tag) use ($sensitiveKeys): ?array {
                if ($tag instanceof PropertyRead) {
                    return [
                        'name' => $tag->getVariableName(),
                        'type' => $tag->getType()->__toString(),
                        'direction' => 'output',
                        'sensitive' => in_array($tag->getVariableName(), $sensitiveKeys, true),
                    ];
                }

                if ($tag instanceof Property) {
                    return [
                        'name' => $tag->getVariableName(),
                        'type' => $tag->getType()->__toString(),
                        'direction' => 'input',
                        'sensitive' => in_array($tag->getVariableName(), $sensitiveKeys, true),
                    ];
                }

                return null;
            })
            ->filter()
            ->sortByDesc('direction')
            ->values()
            ->toArray();
    }

    /**
     * Loads and processes query files from a specified domain path.
     *
     * @param  string  $domainPath  The path to the domain directory containing query files.
     * @return array An array containing details of each query, such as its name,
     *               full class name, and properties.
     */
    private function loadQueriesFor(string $domainPath): array
    {
        $path = $domainPath.DIRECTORY_SEPARATOR.'Queries';

        if (! is_dir($path)) {
            return [];
        }

        return collect(File::allFiles($path))
            ->filter(fn (SplFileInfo $file): bool => $this->isClassFile($file))
            ->filter(fn (SplFileInfo $file): bool => $this->extendsBrainBase($file, Query::class))
            ->values()
            ->map(function (SplFileInfo $task): array {
                $reflection = $this->getReflectionClass($task);
                $group = $task->getRelativePath();

                $properties = [];
                $constructor = $reflection->getConstructor();

                if ($constructor instanceof ReflectionMethod) {
                    $parameters = $constructor->getParameters();

                    foreach ($parameters as $parameter) {
                        $type = $parameter->getType();
                        $properties[] = [
                            'name' => $parameter->getName(),
                            'type' => $type instanceof ReflectionType ? (string) $type : 'mixed',
                        ];
                    }
                }

                return [
                    'name' => $reflection->getShortName(),
                    'fullName' => $reflection->name,
                    'group' => $group !== '' ? $group : null,
                    'properties' => $properties,
                ];
            })
            ->toArray();
    }

    /** Check whether a PHP file declares a class (not a trait, interface, or enum). */
    private function isClassFile(SplFileInfo $file): bool
    {
        $content = file_get_contents($file->getPathname());

        return (bool) preg_match('/^\s*(?:abstract\s+|final\s+|readonly\s+)*class\s+/m', $content);
    }

    /**
     * Whether the class declared in the given file extends the expected Brain base class.
     * Returns false on any reflection error so unparseable or non-Brain files are skipped.
     */
    private function extendsBrainBase(SplFileInfo $file, string $baseClass): bool
    {
        try {
            return $this->getReflectionClass($file)->isSubclassOf($baseClass);
        } catch (Throwable) {
            return false;
        }
    }

    // region Helper Methods

    /**
     * Creates a ReflectionClass instance for a given class or file.
     *
     * @param  SplFileInfo|string  $value  The file path or SplFileInfo object representing the class.
     * @return ReflectionClass Returns a ReflectionClass instance for the resolved class.
     *
     * @throws ReflectionException if the class does not exist or cannot be resolved.
     */
    private function getReflectionClass(SplFileInfo|string $value): ReflectionClass
    {
        if (is_string($value)) {
            $class = $value;
        } else {
            $value = $value instanceof SplFileInfo ? $value->getPathname() : $value;
            $class = $this->getClassFullNameFromFile($value);
        }

        return new ReflectionClass($class);
    }

    /**
     * Retrieves the full class name, including namespace, from a given file path.
     *
     * This method reads the file and uses regular expressions to extract the namespace
     * and class name, ultimately combining them into a fully qualified class name.
     *
     * @param  string  $filePath  The path to the file containing the class definition.
     * @return string Returns the fully qualified class name (namespace + class name).
     */
    private function getClassFullNameFromFile(string $filePath): string
    {
        $content = file_get_contents($filePath);
        $namespace = '';
        $class = '';

        if (preg_match('/namespace\s+(.+?);/', $content, $matches)) {
            $namespace = $matches[1];
        }

        if (preg_match('/class\s+(\w+)/', $content, $matches)) {
            $class = $matches[1];
        }

        return '\\'.($namespace !== '' && $namespace !== '0' ? $namespace.'\\'.$class : $class);
    }

    // endregion
}

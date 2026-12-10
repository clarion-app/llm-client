<?php

namespace ClarionApp\LlmClient\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use ClarionApp\Backend\ApiManager;
use ClarionApp\Backend\ClarionPackageServiceProvider;

class ReindexOperationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Column limits of operation_search_index. VARCHAR limits count
     * characters; TEXT limits count bytes. Strict MariaDB refuses an
     * over-long value (1406) rather than truncating it, which would fail the
     * whole rebuild, so descriptive text is cut and an entry whose identifier
     * or prompt does not fit is skipped.
     */
    private const OPERATION_ID_CHARS = 255;
    private const PACKAGE_NAME_CHARS = 255;
    private const SUMMARY_CHARS = 500;
    private const METHOD_CHARS = 10;
    private const PATH_CHARS = 1000;
    private const TEXT_BYTES = 65535;

    public function handle(): void
    {
        // Truncate existing index
        DB::table('operation_search_index')->truncate();

        // Get all package descriptions
        $packages = ClarionPackageServiceProvider::getPackageDescriptions();

        foreach ($packages as $packageName => $meta) {
            $packageDescription = $meta['description'] ?? '';

            if (mb_strlen($packageName) > self::PACKAGE_NAME_CHARS) {
                Log::warning('Skipping package whose name is longer than ' . self::PACKAGE_NAME_CHARS . ' characters');
                continue;
            }

            // Get short name for this package (e.g., "wizlights" from "@clarion-app/wizlights")
            $shortName = $this->getShortName($packageName);

            // Index custom prompts for this package
            $this->indexCustomPrompts($shortName, $packageDescription, $packageDescription);

            // Get operations for this package
            $operations = ClarionPackageServiceProvider::getPackageOperations($packageName);

            foreach ($operations as $op) {
                $operationId = $op['operationId'] ?? null;
                if (empty($operationId)) {
                    Log::warning("Skipping operation with missing operationId in package {$packageName}");
                    continue;
                }

                // Get full operation details
                $details = ApiManager::getOperationDetails($operationId);
                if (empty((array) $details)) {
                    Log::warning("Skipping operation {$operationId} - no details found");
                    continue;
                }

                $opDetails = $details['details'] ?? [];

                // Extract searchable fields
                $summary = $op['summary'] ?? $opDetails['summary'] ?? '';
                $method = strtoupper($details['method'] ?? 'GET');
                $path = $details['path'] ?? '';

                // Identifiers are never cut: a cut id or path would name an
                // operation that does not exist.
                if (mb_strlen($operationId) > self::OPERATION_ID_CHARS
                    || mb_strlen($method) > self::METHOD_CHARS
                    || mb_strlen($path) > self::PATH_CHARS) {
                    Log::warning('Skipping operation whose id, method or path does not fit the search index', [
                        'operation_id' => mb_substr($operationId, 0, self::OPERATION_ID_CHARS),
                    ]);
                    continue;
                }

                // Extract parameter names for searchable text
                $paramNames = [];
                $paramSchema = [];

                // Path/query parameters — store full raw OpenAPI schema objects
                $pathParams = [];
                $queryParams = [];
                foreach ($opDetails['parameters'] ?? [] as $param) {
                    $name = $param['name'] ?? null;
                    if (!$name) continue;
                    $in = $param['in'] ?? 'query';
                    // Store full raw schema object preserving enums, default, format, min/max, etc.
                    $rawSchema = $param['schema'] ?? ['type' => 'string'];
                    if (!empty($param['description'])) {
                        $rawSchema['description'] = $param['description'];
                    }
                    $paramInfo = [
                        'type' => $rawSchema['type'] ?? 'string',
                        'in' => $in,
                        'description' => $param['description'] ?? '',
                        'required' => !empty($param['required']),
                    ];
                    // Merge all schema fields to preserve full OpenAPI richness
                    foreach ($rawSchema as $key => $val) {
                        if (!array_key_exists($key, $paramInfo)) {
                            $paramInfo[$key] = $val;
                        }
                    }
                    if ($in === 'path') {
                        $pathParams[$name] = $paramInfo;
                    } else {
                        $queryParams[$name] = $paramInfo;
                    }
                    $paramNames[] = $name;
                }
                if (!empty($pathParams)) {
                    $paramSchema['path'] = $pathParams;
                }
                if (!empty($queryParams)) {
                    $paramSchema['query'] = $queryParams;
                }

                // Body parameters — store full raw OpenAPI schema objects
                $requestBody = $opDetails['requestBody'] ?? null;
                if ($requestBody) {
                    $content = $requestBody['content'] ?? [];
                    // Skip non-JSON content types (T022)
                    $jsonSchema = $content['application/json']['schema'] ?? null;
                    if ($jsonSchema && isset($jsonSchema['properties'])) {
                        $bodyRequired = $jsonSchema['required'] ?? [];
                        $bodyParams = [];
                        foreach ($jsonSchema['properties'] as $propName => $propSchema) {
                            $paramNames[] = $propName;
                            // Store full raw schema object for each body property
                            $bodyParams[$propName] = array_merge(
                                $propSchema,
                                [
                                    'in' => 'body',
                                    'required' => in_array($propName, $bodyRequired),
                                ]
                            );
                        }
                        $paramSchema['body'] = $bodyParams;
                    }
                }

                // Build searchable text: summary + method + path + param names + package description
                $searchableParts = array_filter(array_merge(
                    [$summary, $method, $path],
                    $paramNames,
                    [$packageDescription]
                ), fn($p) => !empty($p));

                $searchableText = implode(' ', $searchableParts);

                // Fallback: if searchable_text is empty, use operationId + method + path
                if (empty(trim($searchableText))) {
                    $searchableText = trim("{$operationId} {$method} {$path}");
                    if (empty($searchableText)) {
                        Log::warning("Skipping operation {$operationId} - searchable_text would be empty");
                        continue;
                    }
                }

                $paramSchemaJson = empty($paramSchema) ? null : json_encode($paramSchema);
                if ($paramSchemaJson !== null) {
                    $paramSchemaSize = strlen($paramSchemaJson);
                    if ($paramSchemaSize > 10240) {
                        Log::warning(
                            "paramSchema exceeds 10KB for operation {$operationId}",
                            ['size' => $paramSchemaSize, 'operation_id' => $operationId]
                        );
                    }
                }

                // Insert into index
                DB::table('operation_search_index')->updateOrInsert(
                    ['operation_id' => $operationId],
                    [
                        'package_name' => $packageName,
                        'summary' => $summary ? mb_substr($summary, 0, self::SUMMARY_CHARS) : null,
                        'method' => $method,
                        'path' => $path,
                        'searchable_text' => mb_strcut($searchableText, 0, self::TEXT_BYTES),
                        'param_schema' => $paramSchemaJson,
                        'updated_at' => now(),
                    ]
                );
            }
        }

        Log::info('Operations search index rebuilt successfully');
    }

    /**
     * Index custom prompts from all packages into the search index.
     */
    private function indexCustomPrompts(): void
    {
        $packages = ClarionPackageServiceProvider::getPackageDescriptions();

        foreach ($packages as $packageName => $meta) {
            if (mb_strlen($packageName) > self::PACKAGE_NAME_CHARS) {
                continue; // Warned about in handle().
            }

            $packageDescription = $meta['description'] ?? '';
            $shortName = $this->getShortName($packageName);
            $customPrompts = ClarionPackageServiceProvider::getCustomPrompts($packageName);

            if (empty($customPrompts)) {
                continue;
            }

            foreach ($customPrompts as $promptKey => $promptContent) {
                $operationId = "{$shortName}_{$promptKey}";

                // The id is never cut, and neither is the prompt: a cut
                // prompt would be run as if it were the whole one.
                if (mb_strlen($operationId) > self::OPERATION_ID_CHARS
                    || strlen((string) $promptContent) > self::TEXT_BYTES) {
                    Log::warning('Skipping prompt whose id or content does not fit the search index', [
                        'operation_id' => mb_substr($operationId, 0, self::OPERATION_ID_CHARS),
                    ]);
                    continue;
                }

                // Build searchable text from prompt content + package description
                $searchableText = trim("{$promptContent} {$packageDescription}");

                if (empty($searchableText)) {
                    Log::warning("Skipping prompt {$operationId} - searchable_text would be empty");
                    continue;
                }

                DB::table('operation_search_index')->updateOrInsert(
                    ['operation_id' => $operationId],
                    [
                        'package_name' => $packageName,
                        'type' => 'prompt',
                        'summary' => trim("{$shortName}: {$promptKey}"),
                        'method' => null,
                        'path' => null,
                        'searchable_text' => mb_strcut($searchableText, 0, self::TEXT_BYTES),
                        'param_schema' => null,
                        'prompt_content' => $promptContent,
                        'updated_at' => now(),
                    ]
                );
            }
        }
    }

    /**
     * Extract short name from package name.
     * E.g., "@clarion-app/wizlights" -> "wizlights"
     */
    private function getShortName(string $packageName): string
    {
        $parts = explode('/', $packageName);
        return end($parts);
    }
}

<?php

declare(strict_types=1);

namespace BradSearch\SyncSdk;

use BradSearch\SyncSdk\Client\HttpClient;
use BradSearch\SyncSdk\Client\Transport\Transport;
use BradSearch\SyncSdk\Config\SyncConfig;
use BradSearch\SyncSdk\Config\SyncConfigV2;
use BradSearch\SyncSdk\Exceptions\NotFoundException;
use BradSearch\SyncSdk\V2\ValueObjects\BulkOperations\BulkOperationsRequest;
use BradSearch\SyncSdk\V2\ValueObjects\Index\IndexCreateRequest;
use BradSearch\SyncSdk\V2\ValueObjects\Normalize\NormalizeRequest;
use BradSearch\SyncSdk\V2\ValueObjects\Response\BulkOperationsResponse;
use BradSearch\SyncSdk\V2\ValueObjects\Response\ForceMergeResponse;
use BradSearch\SyncSdk\V2\ValueObjects\Response\IndexCreationResponse;
use BradSearch\SyncSdk\V2\ValueObjects\Response\IndexInfoResponse;
use BradSearch\SyncSdk\V2\ValueObjects\Response\IndexSegmentsResponse;
use BradSearch\SyncSdk\V2\ValueObjects\Response\NormalizeResponse;
use BradSearch\SyncSdk\V2\ValueObjects\Response\QueryConfigurationResponse;
use BradSearch\SyncSdk\V2\ValueObjects\Response\SettingsResponse;
use BradSearch\SyncSdk\V2\ValueObjects\Response\SynonymResponse;
use BradSearch\SyncSdk\V2\ValueObjects\Response\VersionActivateResponse;
use BradSearch\SyncSdk\V2\ValueObjects\Search\QueryConfigurationRequest;
use BradSearch\SyncSdk\V2\ValueObjects\SearchSettings\SearchSettingsRequest;
use BradSearch\SyncSdk\V2\ValueObjects\Synonym\SynonymConfiguration;

class SyncV2Sdk
{
    private readonly HttpClient $httpClient;

    private readonly string $baseApiPath;

    /**
     * @param Transport|null $transport Override the HTTP transport (tests, custom clients); null uses cURL
     */
    public function __construct(
        private readonly SyncConfigV2 $config,
        ?Transport $transport = null,
    ) {
        $syncConfig = new SyncConfig(
            baseUrl: $this->config->apiUrl,
            authToken: $this->config->token,
            timeout: $this->config->timeout,
            connectTimeout: $this->config->connectTimeout,
            retryPolicy: $this->config->retryPolicy,
        );

        $this->httpClient = new HttpClient($syncConfig, $transport);
        $this->baseApiPath = "api/v2/applications/{$this->config->appId}/";
    }

    public function getAppId(): string
    {
        return $this->config->appId;
    }

    public function getBaseApiPath(): string
    {
        return $this->baseApiPath;
    }

    protected function getHttpClient(): HttpClient
    {
        return $this->httpClient;
    }

    /**
     * Create a versioned index with the given request.
     *
     * @param  IndexCreateRequest  $request  The index creation request
     * @return IndexCreationResponse Typed response object
     */
    public function createIndex(IndexCreateRequest $request): IndexCreationResponse
    {
        $response = $this->getHttpClient()->post(
            $this->baseApiPath . 'index',
            $request->jsonSerialize()
        );

        return IndexCreationResponse::fromArray($response);
    }

    /**
     * Get index information including active version and all versions.
     *
     * @return IndexInfoResponse Typed response containing alias_name,
     *                           active_version, active_index, all_versions
     */
    public function getIndexInfo(): IndexInfoResponse
    {
        $response = $this->getHttpClient()->get(
            $this->baseApiPath . 'index/info'
        );

        return IndexInfoResponse::fromArray($response);
    }

    /**
     * List all index versions.
     *
     * @return IndexInfoResponse Typed response with list of versions
     */
    public function listIndexVersions(): IndexInfoResponse
    {
        $response = $this->getHttpClient()->get(
            $this->baseApiPath . 'index/versions'
        );

        return IndexInfoResponse::fromArray($response);
    }

    /**
     * Activate a specific index version for zero-downtime migrations and rollbacks.
     *
     * @param  int  $version  The version number to activate
     * @return VersionActivateResponse Typed response containing previous_version,
     *                                 new_version, alias_name
     */
    public function activateIndexVersion(int $version): VersionActivateResponse
    {
        $response = $this->getHttpClient()->post(
            $this->baseApiPath . 'index/activate',
            ['version' => 'v' . $version]
        );

        return VersionActivateResponse::fromArray($response);
    }

    /**
     * Activate a version even when it holds no documents while the live one does.
     *
     * The engine refuses that swap with 422 on a plain activation, because an empty index over a
     * populated one is a failed sync, not a release. This is the operator's way to say they mean it.
     *
     * @param  int  $version  The version number to activate
     * @return VersionActivateResponse Typed response containing previous_version,
     *                                 new_version, alias_name
     */
    public function forceActivateIndexVersion(int $version): VersionActivateResponse
    {
        $response = $this->getHttpClient()->post(
            $this->baseApiPath . 'index/activate',
            ['version' => 'v' . $version, 'force' => true]
        );

        return VersionActivateResponse::fromArray($response);
    }

    /**
     * Merge state of the live index: segments, size, free disk, running merge or rewrite.
     */
    public function getIndexSegments(): IndexSegmentsResponse
    {
        $response = $this->getHttpClient()->get(
            $this->baseApiPath . 'index/segments'
        );

        return IndexSegmentsResponse::fromArray($response);
    }

    /**
     * Merge the live index down to one segment in the background, so fuzzy queries run faster.
     *
     * Not retried: the engine answers at once, and a repeat would queue a second merge.
     * The engine refuses with 503 (TransientApiException, details.reason in the body) while a
     * merge or rewrite runs, or when one more copy of the index would pass the disk high watermark.
     *
     * @return ForceMergeResponse Typed response with the merged index and the OpenSearch task id
     */
    public function forceMergeIndex(): ForceMergeResponse
    {
        $response = $this->getHttpClient()->post(
            $this->baseApiPath . 'index/forcemerge'
        );

        return ForceMergeResponse::fromArray($response);
    }

    /**
     * Delete a specific index version.
     *
     * @param  int  $version  The version number to delete
     * @return array<string, mixed> Raw API response with status and message.
     *                              A version that is already gone counts as deleted.
     */
    public function deleteIndexVersion(int $version): array
    {
        try {
            return $this->getHttpClient()->delete(
                $this->baseApiPath . 'index/version/' . $version
            );
        } catch (NotFoundException $e) {
            // A retry after a lost reply lands here. Any other 404 (wrong URL) still throws.
            if (! str_contains($e->getMessage(), 'Index version not found')) {
                throw $e;
            }

            return ['status' => 'success', 'message' => 'Index version not found, nothing to delete'];
        }
    }

    /**
     * Set query configuration for search behavior.
     *
     * @param  QueryConfigurationRequest  $config  The query configuration request
     * @return QueryConfigurationResponse Typed response containing status, index_name, cache_ttl_hours
     */
    public function setConfiguration(QueryConfigurationRequest $config): QueryConfigurationResponse
    {
        $response = $this->getHttpClient()->post(
            $this->baseApiPath . 'configuration',
            $config->jsonSerialize()
        );

        return QueryConfigurationResponse::fromArray($response);
    }

    /**
     * Get query configuration.
     *
     * @return QueryConfigurationResponse Typed response with configuration data
     */
    public function getConfiguration(): QueryConfigurationResponse
    {
        $response = $this->getHttpClient()->get(
            $this->baseApiPath . 'configuration'
        );

        return QueryConfigurationResponse::fromArray($response);
    }

    /**
     * Update query configuration.
     *
     * @param  QueryConfigurationRequest  $config  Configuration request to update
     * @return QueryConfigurationResponse Typed response
     */
    public function updateConfiguration(QueryConfigurationRequest $config): QueryConfigurationResponse
    {
        $response = $this->getHttpClient()->put(
            $this->baseApiPath . 'configuration',
            $config->jsonSerialize()
        );

        return QueryConfigurationResponse::fromArray($response);
    }

    /**
     * Delete query configuration.
     *
     * @return array<string, mixed> Raw API response
     */
    public function deleteConfiguration(): array
    {
        return $this->getHttpClient()->delete(
            $this->baseApiPath . 'configuration'
        );
    }

    /**
     * Set search synonyms for a specific language.
     *
     * @deprecated Synonyms are query-time rules now. Send them as `synonym_rules`
     *             in the search configuration (SearchSettingsRequest::$synonymRules).
     *             This endpoint writes to the active index only and is removed one release later.
     *
     * @param  SynonymConfiguration  $config  The synonym configuration
     * @return SynonymResponse Typed response containing language, synonym_count, requires_reindex
     */
    public function setSynonyms(SynonymConfiguration $config): SynonymResponse
    {
        $response = $this->getHttpClient()->post(
            $this->baseApiPath . 'synonyms',
            $config->jsonSerialize()
        );

        return SynonymResponse::fromArray($response);
    }

    /**
     * Get search synonyms for a specific language.
     *
     * @deprecated Reads the active index's synonym filter, not `synonym_rules`.
     *             Removed one release later; read rules from the search configuration.
     *
     * The returned response always carries a non-null synonyms array (empty
     * when there are none), unlike SynonymResponse::fromArray() called directly
     * without a synonyms key, which yields null.
     *
     * @param  string  $language  Language code (e.g., "en", "lt")
     * @return SynonymResponse Typed response with synonyms data
     */
    public function getSynonyms(string $language): SynonymResponse
    {
        $response = $this->getHttpClient()->get(
            $this->baseApiPath . 'synonyms?language=' . urlencode($language)
        );

        return SynonymResponse::fromArray(
            $this->withSynonymGetDefaults($response, $language)
        );
    }

    /**
     * The GET endpoint may omit synonym_count/requires_reindex; default them so
     * SynonymResponse::fromArray() always receives its required fields.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function withSynonymGetDefaults(array $response, string $language): array
    {
        $synonyms = $response['synonyms'] ?? [];
        $synonyms = is_array($synonyms) ? $synonyms : [];

        return [
            'language' => $response['language'] ?? $language,
            'synonym_count' => $response['synonym_count'] ?? count($synonyms),
            'requires_reindex' => $response['requires_reindex'] ?? false,
            'synonyms' => $synonyms,
        ];
    }

    /**
     * Delete search synonyms for a specific language.
     *
     * @deprecated Clears the active index's synonym filter, not `synonym_rules`.
     *             Removed one release later; remove rules from the search configuration instead.
     *
     * @param  string  $language  Language code (e.g., "en", "lt")
     * @return array<string, mixed> Raw API response
     */
    public function deleteSynonyms(string $language): array
    {
        return $this->getHttpClient()->delete(
            $this->baseApiPath . 'synonyms?language=' . urlencode($language)
        );
    }

    /**
     * Perform bulk product operations (index, update, delete).
     *
     * @param  BulkOperationsRequest  $request  The bulk operations request
     * @return BulkOperationsResponse Typed response with operation results
     */
    public function bulkOperations(BulkOperationsRequest $request): BulkOperationsResponse
    {
        $indexName = $this->config->targetIndex ?? $this->config->appId;
        $path = $this->baseApiPath . 'index/' . urlencode($indexName) . '/bulk-operations';

        // Idempotent: every operation is keyed by product id, so a retried batch is a harmless overwrite.
        $response = $this->getHttpClient()->post(
            $path,
            $request->jsonSerialize(),
            idempotent: true
        );

        return BulkOperationsResponse::fromArray($response);
    }

    /**
     * Create search settings.
     *
     * @param  SearchSettingsRequest  $settings  Search settings configuration
     * @return SettingsResponse Typed response
     */
    public function createSearchSettings(SearchSettingsRequest $settings): SettingsResponse
    {
        $response = $this->getHttpClient()->post(
            $this->baseApiPath . 'configuration',
            $settings->jsonSerialize()
        );

        return SettingsResponse::fromArray($response);
    }

    /**
     * Get search settings for the application.
     *
     * @return array<string, mixed> Raw API response with settings data
     */
    public function getSearchSettings(): array
    {
        return $this->getHttpClient()->get(
            $this->baseApiPath . 'configuration'
        );
    }

    /**
     * Update search settings for the application.
     *
     * @param  SearchSettingsRequest  $settings  Search settings to update
     * @return SettingsResponse Typed response
     */
    public function updateSearchSettings(SearchSettingsRequest $settings): SettingsResponse
    {
        $response = $this->getHttpClient()->put(
            $this->baseApiPath . 'configuration',
            $settings->jsonSerialize()
        );

        return SettingsResponse::fromArray($response);
    }

    /**
     * Delete search settings for the application.
     *
     * @return array<string, mixed> Raw API response
     */
    public function deleteSearchSettings(): array
    {
        return $this->getHttpClient()->delete(
            $this->baseApiPath . 'configuration'
        );
    }

    /**
     * Normalize field values into a percentage range [1, 999] for consistent sorting.
     *
     * @param  NormalizeRequest  $request  The normalization request containing fields to normalize
     * @return NormalizeResponse Typed response with per-field normalization results
     */
    public function normalize(NormalizeRequest $request): NormalizeResponse
    {
        // Idempotent: a pure computation over the request payload, safe to repeat.
        $response = $this->getHttpClient()->post(
            $this->baseApiPath . 'normalize',
            $request->jsonSerialize(),
            idempotent: true
        );

        return NormalizeResponse::fromArray($response);
    }

    /**
     * Refresh search settings by triggering Go to pull from the SaaS platform.
     *
     * Instead of pushing the full configuration payload, this calls the Go service's
     * /refresh endpoint which pulls the latest settings from the platform and caches them.
     *
     * @return SettingsResponse Typed response with refreshed settings
     */
    public function refreshConfiguration(): SettingsResponse
    {
        $response = $this->getHttpClient()->post(
            $this->baseApiPath . 'configuration/refresh'
        );

        return SettingsResponse::fromArray($response);
    }
}

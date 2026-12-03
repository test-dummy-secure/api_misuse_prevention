<?php

namespace App\Services\Analysis;

use App\Models\DiscoveredApi;

class CategorySuggester
{
    /**
     * Derive category suggestions from gateway metadata only.
     *
     * @return array<int, array{slug: string, confidence: float, reasoning: string}>
     */
    public function suggest(DiscoveredApi $api): array
    {
        $path = strtolower((string) $api->path);
        $segments = array_values(array_filter(explode('/', $path), static fn ($segment) => $segment !== ''));
        $pluginKeys = $this->pluginKeys($api->plugins);
        $labels = is_array($api->labels) ? $api->labels : [];
        $labelText = strtolower((string) json_encode($labels, JSON_UNESCAPED_SLASHES));
        $metadataText = strtolower(implode(' ', array_filter([
            $api->name,
            $api->service_name,
            $api->description,
            strtoupper(implode(' ', $api->methods ?? [])),
            $labelText,
            implode(' ', $pluginKeys),
        ])));

        $suggestions = [];

        $add = function (string $slug, float $confidence, string $reason) use (&$suggestions): void {
            if (! isset($suggestions[$slug])) {
                $suggestions[$slug] = [
                    'slug' => $slug,
                    'confidence' => $confidence,
                    'reasoning' => $reason,
                ];

                return;
            }

            if ($confidence > $suggestions[$slug]['confidence']) {
                $suggestions[$slug]['confidence'] = $confidence;
                $suggestions[$slug]['reasoning'] = $reason;
            }
        };

        if ($this->hasSegment($segments, ['auth', 'login', 'logout', 'token', 'oauth', 'session', 'password', 'mfa', 'otp', 'refresh'])
            || $this->hasPlugin($pluginKeys, ['key-auth', 'jwt-auth', 'basic-auth', 'hmac-auth', 'oauth'])) {
            $add('authentication', 92, 'Authentication keywords or gateway auth plugin detected.');
        }

        if ($this->hasSegment($segments, ['user', 'users', 'profile', 'profiles', 'account', 'accounts', 'membership', 'me'])) {
            $add('user-management', 88, 'User or profile path segment detected.');
        }

        if ($this->hasSegment($segments, ['admin', 'administrator', 'manage', 'management'])) {
            $add('admin', 86, 'Administrative path segment detected.');
        }

        if ($this->hasSegment($segments, ['payment', 'payments', 'pay', 'checkout', 'billing', 'invoice', 'invoices', 'refund', 'refunds', 'transaction', 'transactions'])) {
            $add('payment', 90, 'Payment or billing path segment detected.');
        }

        if ($this->hasSegment($segments, ['order', 'orders', 'cart', 'carts', 'checkout', 'purchase', 'purchases'])) {
            $add('order-management', 84, 'Order or cart path segment detected.');
        }

        if ($this->hasSegment($segments, ['product', 'products', 'catalog', 'catalogs', 'sku', 'skus'])) {
            $add('product-management', 88, 'Product or catalog path segment detected.');
        }

        if ($this->hasSegment($segments, ['inventory', 'inventories', 'stock', 'warehouse', 'warehouses', 'supplier', 'suppliers'])) {
            $add('inventory', 88, 'Inventory or stock path segment detected.');
        }

        if ($this->hasSegment($segments, ['customer', 'customers', 'crm', 'client', 'clients', 'contact', 'contacts'])) {
            $add('customer-management', 86, 'Customer or CRM path segment detected.');
        }

        if ($this->hasSegment($segments, ['file', 'files', 'upload', 'uploads', 'download', 'downloads', 'media', 'document', 'documents', 'attachment', 'attachments', 'image', 'images'])) {
            $add('file-management', 86, 'File or media path segment detected.');
        }

        if ($this->hasSegment($segments, ['data', 'dataset', 'datasets', 'export', 'exports', 'import', 'imports', 'record', 'records'])) {
            $add('data-management', 78, 'Data or export/import path segment detected.');
        }

        if ($this->hasSegment($segments, ['report', 'reports', 'analytics', 'stats', 'statistics', 'metrics', 'dashboard'])) {
            $add('reporting', 84, 'Reporting or analytics path segment detected.');
        }

        $visibility = strtolower((string) ($labels['visibility'] ?? ''));
        if ($visibility === 'public'
            || str_starts_with($path, 'public/')
            || str_contains($metadataText, 'public api')) {
            $add('public-api', 55, 'Public visibility metadata or public path detected.');
        }

        if ($suggestions === []) {
            return [[
                'slug' => 'unknown',
                'confidence' => 10.0,
                'reasoning' => 'No reliable category signal was found in path, method, plugins, labels, or metadata.',
            ]];
        }

        uasort($suggestions, static fn (array $left, array $right) => $right['confidence'] <=> $left['confidence']);

        return array_slice(array_values($suggestions), 0, 5);
    }

    private function hasSegment(array $segments, array $keywords): bool
    {
        return array_intersect($segments, $keywords) !== [];
    }

    private function hasPlugin(array $pluginKeys, array $names): bool
    {
        return array_intersect($pluginKeys, $names) !== [];
    }

    /**
     * @return array<int, string>
     */
    private function pluginKeys(mixed $plugins): array
    {
        if (! is_array($plugins)) {
            return [];
        }

        return array_values(array_filter(
            array_keys($plugins),
            static fn ($key) => is_string($key)
        ));
    }
}

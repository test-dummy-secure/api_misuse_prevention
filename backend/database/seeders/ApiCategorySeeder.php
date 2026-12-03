<?php

namespace Database\Seeders;

use App\Models\ApiCategory;
use Illuminate\Database\Seeder;

class ApiCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['slug' => 'authentication', 'name' => 'Authentication', 'description' => 'Login, token, session and identity verification APIs.'],
            ['slug' => 'user-management', 'name' => 'User Management', 'description' => 'User, profile, account and membership APIs.'],
            ['slug' => 'admin', 'name' => 'Admin', 'description' => 'Administrative and management APIs.'],
            ['slug' => 'payment', 'name' => 'Payment', 'description' => 'Payment, billing, invoice and transaction APIs.'],
            ['slug' => 'order-management', 'name' => 'Order Management', 'description' => 'Order, cart and purchase APIs.'],
            ['slug' => 'product-management', 'name' => 'Product Management', 'description' => 'Product and catalog APIs.'],
            ['slug' => 'inventory', 'name' => 'Inventory', 'description' => 'Inventory, stock, warehouse and supplier APIs.'],
            ['slug' => 'customer-management', 'name' => 'Customer Management', 'description' => 'Customer, CRM, client and contact APIs.'],
            ['slug' => 'file-management', 'name' => 'File Management', 'description' => 'File, media, document and upload/download APIs.'],
            ['slug' => 'data-management', 'name' => 'Data Management', 'description' => 'Data, record, import and export APIs.'],
            ['slug' => 'reporting', 'name' => 'Reporting', 'description' => 'Reporting, analytics, statistics and dashboard APIs.'],
            ['slug' => 'public-api', 'name' => 'Public API', 'description' => 'Publicly exposed or open APIs.'],
            ['slug' => 'other', 'name' => 'Other', 'description' => 'APIs that do not fit another category.'],
            ['slug' => 'unknown', 'name' => 'Unknown', 'description' => 'Insufficient metadata to classify the API.'],
        ];

        foreach ($categories as $category) {
            ApiCategory::updateOrCreate(
                ['slug' => $category['slug']],
                [
                    'name' => $category['name'],
                    'description' => $category['description'],
                    'is_system' => true,
                ]
            );
        }
    }
}

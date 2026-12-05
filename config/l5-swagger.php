
<?php

return [

    'default' => 'partner',

    'documentations' => [

        /*
        |--------------------------------------------------------------------------
        | Partner API Documentation
        |--------------------------------------------------------------------------
        */

        'partner' => [

            'api' => [
                'title' => 'Salon Partner API',
            ],

            'routes' => [
                'api'  => 'api/documentation/partner',
                'docs' => 'docs/partner',
                'oauth2_callback' => 'api/partner/oauth2-callback',
            ],

            'paths' => [
                'use_absolute_path' => env('L5_SWAGGER_USE_ABSOLUTE_PATH', true),

                'swagger_ui_assets_path' => env(
                    'L5_SWAGGER_UI_ASSETS_PATH',
                    'vendor/swagger-api/swagger-ui/dist/'
                ),

                'docs_json' => 'partner-docs.json',
                'docs_yaml' => 'partner-docs.yaml',

                'format_to_use_for_docs' => env(
                    'L5_FORMAT_TO_USE_FOR_DOCS',
                    'json'
                ),

                'annotations' => [
                    base_path('app/Docs/PartnerDoc.php'),
                    base_path('app/Http/Controllers/Api/Partner'),
                ],
            ],
        ],

        /*
        |--------------------------------------------------------------------------
        | Customer API Documentation
        |--------------------------------------------------------------------------
        */

        'customer' => [

            'api' => [
                'title' => 'Salon Customer API',
            ],

            'routes' => [
                'api'  => 'api/documentation/customer',
                'docs' => 'docs/customer',
                'oauth2_callback' => 'api/customer/oauth2-callback',
            ],

            'paths' => [
                'use_absolute_path' => env('L5_SWAGGER_USE_ABSOLUTE_PATH', true),

                'swagger_ui_assets_path' => env(
                    'L5_SWAGGER_UI_ASSETS_PATH',
                    'vendor/swagger-api/swagger-ui/dist/'
                ),

                'docs_json' => 'customer-docs.json',
                'docs_yaml' => 'customer-docs.yaml',

                'format_to_use_for_docs' => env(
                    'L5_FORMAT_TO_USE_FOR_DOCS',
                    'json'
                ),

                'annotations' => [
                    base_path('app/Docs/CustomerDoc.php'),
                    base_path('app/Http/Controllers/Api/Customer'),
                ],
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Default Configuration
    |--------------------------------------------------------------------------
    */

    'defaults' => [

        'routes' => [

            'docs' => 'docs',

            'oauth2_callback' => 'api/oauth2-callback',

            'middleware' => [
                'api'             => [],
                'asset'           => [],
                'docs'            => [],
                'oauth2_callback' => [],
            ],

            'group_options' => [],
        ],

        'paths' => [

            'docs' => storage_path('api-docs'),

            'views' => base_path('resources/views/vendor/l5-swagger'),

            'base' => env('L5_SWAGGER_BASE_PATH', null),

            'excludes' => [],
        ],

        'scanOptions' => [

            'mode' => env('L5_SWAGGER_SCAN_MODE', 'classic'),

            'generator_factory' => null,

            'builder_factory' => null,

            'default_processors_configuration' => [],

            'analyser' => null,

            'analysis' => null,

            'processors' => [],

            'pattern' => null,

            'exclude' => [],

            'open_api_spec_version' =>
                env(
                    'L5_SWAGGER_OPEN_API_SPEC_VERSION',
                    \L5Swagger\Generator::OPEN_API_DEFAULT_SPEC_VERSION
                ),
        ],

        'securityDefinitions' => [
            'securitySchemes' => [],
            'security' => [[]],
        ],

        'generate_always' => env('L5_SWAGGER_GENERATE_ALWAYS', false),

        'generate_yaml_copy' => env('L5_SWAGGER_GENERATE_YAML_COPY', false),

        'proxy' => false,

        'additional_config_url' => null,

        'operations_sort' => env('L5_SWAGGER_OPERATIONS_SORT', null),

        'validator_url' => null,

        'ui' => [

            'display' => [
                'dark_mode' => env('L5_SWAGGER_UI_DARK_MODE', false),

                'doc_expansion' => env(
                    'L5_SWAGGER_UI_DOC_EXPANSION',
                    'none'
                ),

                'filter' => env('L5_SWAGGER_UI_FILTERS', true),
            ],

            'authorization' => [

                'persist_authorization' => env(
                    'L5_SWAGGER_UI_PERSIST_AUTHORIZATION',
                    true
                ),

                'oauth2' => [
                    'use_pkce_with_authorization_code_grant' => false,
                ],
            ],
        ],

        'constants' => [
            'L5_SWAGGER_CONST_HOST' => env(
                'L5_SWAGGER_CONST_HOST',
                'http://my-default-host.com'
            ),
        ],
    ],
];

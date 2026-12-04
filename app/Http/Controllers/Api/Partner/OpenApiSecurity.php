<?php

namespace App\Http\Controllers\Api\Partner;

use OpenApi\Attributes as OA;

#[OA\SecurityScheme(
    securityScheme: 'bearerAuth',
    type: 'http',
    scheme: 'bearer',
    bearerFormat: 'Sanctum',
    description: 'Paste only the token (without the word Bearer)'
)]
class OpenApiSecurity
{
}
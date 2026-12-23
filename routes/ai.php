<?php

use App\Mcp\Servers\LaraowlServer;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

Mcp::web('/mcp', LaraowlServer::class)->middleware(['auth:sanctum', CheckAbilities::class.':mcp:read']);

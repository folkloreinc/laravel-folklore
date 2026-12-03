<?php

namespace Folklore\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\View;

/**
 * @deprecated It serves the webpack dev server until Vite helpers replace it
 * (docs/decisions/0012). Removed in 3.0.
 */
class LocalMiddleware
{
    public function handle($request, Closure $next)
    {
        View::share('inWebpack', $request->header('x-webpack-dev-server', false) === 'true');

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        // أدمن مفعّل فقط
        if ($request->user() && $request->user()->isAdmin()) {
            return $next($request);
        }

        return response()->json(['message' => 'غير مصرح لك بالوصول لهذه الصفحة.'], 403);
    }
}

<?php

namespace App\Http\Middleware;

use App\Services\AuthService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ValidateHrmsSession
{
    public function __construct(
        private readonly AuthService $authService,
    ) {}

    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user) {
            try {
                $this->authService->assertTokenSessionVersion($user);
            } catch (ValidationException) {
                return response()->json(['error' => 'Session expired. Please sign in again.'], 401);
            }
            // Someone still signed in when their last working day passes is signed out on the next request.
            // "Session expired" is what the web proxy looks for to clear the login cookies.
            if ($ended = $this->authService->accessEndedMessage($user)) {
                return response()->json(['error' => 'Session expired. '.$ended], 401);
            }
        }

        return $next($request);
    }
}

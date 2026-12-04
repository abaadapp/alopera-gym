<?php

namespace App\Modules\Gym\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Records what a ZKTeco PUSH device sends (/iclock/cdata, /iclock/getrequest, …), so its driver can be written from the
 * maker's protocol document and from what this very device says. Capture only: the answer is always a plain "OK", which
 * carries no command, and nothing in the club is read or changed.
 *
 * Only the serial numbers in services.zk_push.capture_serials are recorded; any other request is a 404 and leaves no
 * trace beyond the web server's own log. A body is kept up to capture_max_bytes (a photo would be far longer).
 */
final class ZkPushCaptureController
{
    public function __invoke(Request $request, string $path): Response
    {
        $serial = (string) $request->query('SN', '');
        $allowed = config('services.zk_push.capture_serials', []);

        if ($serial === '' || ! in_array($serial, $allowed, true)) {
            abort(404);
        }

        $max = (int) config('services.zk_push.capture_max_bytes', 16384);
        $body = $request->getContent();
        $kept = substr($body, 0, $max);

        Log::channel('zkpush')->info('zkpush '.$request->method().' /iclock/'.$path, [
            'sn' => $serial,
            'ip' => $request->ip(),
            'query' => $request->query(),
            'content_type' => $request->header('Content-Type'),
            'user_agent' => $request->userAgent(),
            'bytes' => strlen($body),
            'truncated' => strlen($body) > $max,
            'body' => mb_check_encoding($kept, 'UTF-8') ? $kept : 'base64:'.base64_encode($kept),
        ]);

        return response('OK', 200, ['Content-Type' => 'text/plain']);
    }
}

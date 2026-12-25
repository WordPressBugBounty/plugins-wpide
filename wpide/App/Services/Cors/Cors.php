<?php

namespace WPIDE\App\Services\Cors;

use WPIDE\App\Kernel\Request;
use WPIDE\App\Kernel\Response;
use WPIDE\App\Services\Service;

/**
 * @codeCoverageIgnore
 */
class Cors implements Service
{
    protected $request;

    protected $response;

    public function __construct(Request $request, Response $response)
    {
        $this->request = $request;
        $this->response = $response;
    }

    public function init(array $config = [])
    {
        if ($config['enabled'] !== true) {
            return;
        }

        $origin = (string) $this->request->headers->get('Origin');

        // This site's own addresses, and those added with the allowed_http_origins filter.
        if (!self::isAllowed($origin)) {
            return;
        }

        $this->response->headers->set('Access-Control-Allow-Origin', $origin);
        $this->response->headers->set('Access-Control-Allow-Credentials', 'true');
        $this->response->headers->set('Access-Control-Expose-Headers', 'x-csrf-token');

        if ($this->request->server->get('REQUEST_METHOD') == 'OPTIONS') {
            $this->response->headers->set('Access-Control-Allow-Headers', 'content-type, x-csrf-token');
            $this->response->send();
            die;
        }
    }

    public static function isAllowed(string $origin): bool
    {
        return $origin !== '' && is_allowed_http_origin($origin) !== '';
    }
}

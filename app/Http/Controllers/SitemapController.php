<?php

namespace App\Http\Controllers;

use App\Services\Sitemap\SitemapGenerator;
use Illuminate\Http\Response;

class SitemapController extends Controller
{
    public function index(SitemapGenerator $generator): Response
    {
        $origin = $generator->siteOrigin();
        if ($origin === null && app()->environment('production')) {
            return response('Sitemap site origin is not configured (MARKETING_SITE_URL).', 503)
                ->header('Content-Type', 'text/plain; charset=utf-8')
                ->header('Cache-Control', 'no-store');
        }

        $xml = $generator->toXml();

        return response($xml, 200)
            ->header('Content-Type', 'application/xml; charset=utf-8')
            ->header('Cache-Control', 'public, max-age=300');
    }
}

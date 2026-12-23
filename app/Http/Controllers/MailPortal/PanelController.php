<?php

namespace App\Http\Controllers\MailPortal;

use App\Http\Controllers\Controller;
use App\Models\MailManagerAccess;
use App\Services\Comail\ComailDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The customer's mail panel (public/js/mail-panel.js over `/api`) and the starred mailboxes.
 */
class PanelController extends Controller
{
    /** Path => page name in mail-panel.js; both are the same word. */
    public const PAGES = ['kutular', 'yonlendirmeler', 'guvenlik', 'alan-adlari', 'tasima', 'paket'];

    private const FAVORITES_MAX = 200;

    public function show(Request $request): Response
    {
        $access = $this->access($request);

        return response()->view('mail-portal.panel', ['panel' => [
            'base' => '/api',
            'csrf' => $request->session()->token(),
            'page' => $request->path(),
            'favorites' => array_values($access->favorites ?? []),
            'urls' => [
                'favorites' => '/favoriler',
                'login' => '/giris',
                'logout' => '/cikis',
                'pages' => array_combine(self::PAGES, array_map(static fn (string $page): string => '/'.$page, self::PAGES)),
            ],
            'header' => [
                'title' => (string) $access->site->name,
                'account' => ['name' => (string) $access->manager->name, 'email' => (string) $access->manager->email],
                'links' => $request->attributes->get('mailAccesses')->count() > 1
                    ? [['label' => 'Müşteri değiştir', 'url' => '/musteri']]
                    : [],
            ],
        ]]);
    }

    public function favorite(Request $request): JsonResponse
    {
        $access = $this->access($request);
        $address = $request->input('address');
        $address = is_string($address) ? strtolower(trim($address)) : '';
        $domains = $access->site->comailDomains()->pluck('domain')->map(static fn (mixed $domain): string => strtolower((string) $domain));
        if (strlen($address) > 320 || ! $domains->contains(ComailDirectory::domainOf($address))) {
            return response()->json(['ok' => false, 'error' => 'not_found', 'message' => 'Posta kutusu bulunamadı.'], 404);
        }

        $favorites = array_values(array_diff($access->favorites ?? [], [$address]));
        if ($request->boolean('favorite')) {
            if (count($favorites) >= self::FAVORITES_MAX) {
                return response()->json(['ok' => false, 'error' => 'validation_failed', 'message' => 'En fazla '.self::FAVORITES_MAX.' favori seçebilirsiniz.'], 422);
            }
            $favorites[] = $address;
        }
        $access->forceFill(['favorites' => $favorites])->save();

        return response()->json(['ok' => true, 'favorites' => $favorites]);
    }

    private function access(Request $request): MailManagerAccess
    {
        return $request->attributes->get('mailAccess');
    }
}

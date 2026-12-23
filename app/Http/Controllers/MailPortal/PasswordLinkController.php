<?php

namespace App\Http\Controllers\MailPortal;

use App\Http\Controllers\Controller;
use App\Models\MailPasswordLink;
use App\Models\MailServer;
use App\Services\Comail\ComailException;
use App\Services\Comail\ComailWebmailHost;
use App\Services\Comail\MailcowException;
use App\Services\MailCustomers\MailPasswordLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `/sifre/{token}`: the user of a mailbox sets its password. No sign-in, session or cookie: the
 * token is the proof, so there is no CSRF token either. Every unusable link gets the same page.
 */
class PasswordLinkController extends Controller
{
    public function __construct(private readonly MailPasswordLinks $links) {}

    public function show(string $token): Response
    {
        $link = $this->links->find($token);

        return $link === null ? $this->unusable() : $this->form($link);
    }

    public function store(Request $request, string $token, ComailWebmailHost $webmail): Response
    {
        $link = $this->links->find($token);
        if ($link === null) {
            return $this->unusable();
        }

        $password = $request->input('password');
        $password = is_string($password) ? $password : '';
        if ($password !== $request->input('password_confirmation')) {
            return $this->form($link, 'İki şifre aynı değil. Yeniden yazın.', 422);
        }

        try {
            $this->links->consume($token, $password);
        } catch (ComailException $exception) {
            return $exception->error === 'link_invalid'
                ? $this->unusable()
                : $this->form($link, $exception->getMessage(), $exception->status);
        } catch (MailcowException $exception) {
            Log::warning('mail_portal.password_link_failed', ['site_id' => $link->site_id, 'error' => $exception->error]);

            return $this->form($link, $exception->isUnreachable()
                ? 'E-posta sunucusuna ulaşılamadı, şifreniz değişmedi. Biraz sonra yeniden deneyin.'
                : 'Şifre kaydedilemedi: '.$exception->turkishMessage(), $exception->isUnreachable() ? 502 : 422);
        }

        return response()->view('mail-portal.password-done', [
            'address' => $link->address,
            'webmailUrl' => $this->webmailUrl($webmail, $link->address),
        ]);
    }

    private function form(MailPasswordLink $link, ?string $error = null, int $status = 200): Response
    {
        return response()->view('mail-portal.password', ['address' => $link->address, 'error' => $error], $status);
    }

    private function unusable(): Response
    {
        return response()->view('mail-portal.message', [
            'title' => 'Bu bağlantı artık kullanılamıyor',
            'text' => 'Bağlantı bir kez kullanılır ve 24 saat geçerlidir. E-posta hesabınızı yöneten kişiden yeni bir bağlantı isteyin.',
        ], 410);
    }

    private function webmailUrl(ComailWebmailHost $webmail, string $address): ?string
    {
        try {
            $server = MailServer::comail();

            return $server === null ? null : $webmail->forAddress($server, $address);
        } catch (Throwable) {
            return null;
        }
    }
}

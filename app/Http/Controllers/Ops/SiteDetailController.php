<?php

namespace App\Http\Controllers\Ops;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Ops\Concerns\LoadsSiteOpsContext;
use App\Models\MailPackage;
use App\Models\MailServer;
use App\Models\Site;
use App\Models\Theme;
use App\Services\Agent\SiteHealthEvaluator;
use App\Services\Cloudflare\CloudflareAccounts;
use App\Services\Coolify\CoolifyDeploymentSync;
use App\Services\Mail\PlatformMailResolver;
use App\Services\Mail\PlatformNotificationCatalog;
use App\Services\Mail\SiteMailOrderBinder;
use App\Services\Ops\WaitingDeployQueue;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class SiteDetailController extends Controller
{
    use LoadsSiteOpsContext;

    public function __invoke(
        Request $request,
        Site $site,
        SiteHealthEvaluator $agentHealth,
        SiteMailOrderBinder $mailBinder,
        PlatformMailResolver $platformMail,
    ): View {
        $this->authorize('view', $site);

        try {
            app(CoolifyDeploymentSync::class)->recoverSiteIfLatestFinished($site);
            $site->refresh();
        } catch (\Throwable) {
            // Stale Error chip must not break the detail page.
        }

        $site->load([
            'primaryDomainRecord',
            'domains',
            'themeInstallations.theme',
            'coolifyConnection',
            'mailServer',
            'mailBindings',
            'mailboxRequests',
            'mailPackage',
            'comailDomains',
            'cloudflareAccount',
            'activeThemeInstallation.theme',
            'searchIntegration',
            'turnstile.cloudflareAccount',
        ]);

        $user = $request->user();
        // The Admins tab fetches ops.sites.admins.panel on first view; no agent call here.
        $canManageAdmins = $user?->can('manageAdmins', $site) ?? false;

        return view('ops.sites.show', [
            'site' => $site,
            'packageCard' => SiteAgreementController::cardData($request, $site),
            'canEdit' => $user?->can('update', $site) ?? false,
            'canDelete' => $user?->can('delete', $site) ?? false,
            'canProvision' => ($user?->can('provision', $site) ?? false)
                && $site->canBeProvisioned(),
            'canSwitchChannel' => ($user?->can('switchChannel', $site) ?? false)
                && $site->canSwitchChannel(),
            'canForceChannel' => $user?->hasRole(OpsRole::SuperAdmin->value) ?? false,
            'canCheckHealth' => $user?->can('checkHealth', $site) ?? false,
            'canChangePublishStatus' => $user?->can('update', $site) ?? false,
            'canInjectAgentSecret' => ($user?->can('update', $site) ?? false)
                && filled($site->coolify_app_uuid),
            'canRotateAgentSecret' => ($user?->can('ops.danger') ?? false)
                && filled($site->coolify_app_uuid),
            'canSyncCoolify' => ($user?->can('update', $site) ?? false)
                && filled($site->coolify_app_uuid),
            'canLiveSync' => ($user?->can('update', $site) ?? false)
                && filled($site->primary_domain),
            'canActivate' => ($user?->can('update', $site) ?? false)
                && $site->canBeActivated(),
            'canDeactivate' => ($user?->can('update', $site) ?? false)
                && $site->canBeDeactivated(),
            'canForceDelete' => $user?->can('forceDelete', $site) ?? false,
            'canManageAdmins' => $canManageAdmins,
            'canToggleAdminActive' => $user?->can('toggleAdminActive', $site) ?? false,
            'canDestroyAdmin' => $user?->can('destroyAdmin', $site) ?? false,
            'agentHealth' => $agentHealth,
            'channelSwitchTargets' => $this->channelSwitchTargets($site),
            'channelSwitchInProgress' => $site->status === SiteStatus::Deploying,
            'deployments' => $site->deployments()
                ->notWaiting()
                ->with('requestedBy')
                ->orderByDesc('started_at')
                ->orderByDesc('id')
                ->limit(25)
                ->get(),
            // Deploys held in the Plane line (host at its build cap), with their place.
            'waitingDeployments' => app(WaitingDeployQueue::class)->forSite($site),
            'coolifyAppUrl' => $site->coolifyUiUrl(),
            'themeInstallations' => $site->themeInstallations,
            'assignableThemes' => $this->assignableThemes($site),
            'canAssignTheme' => $user?->can('assign', Theme::class) ?? false,
            'mailServers' => MailServer::query()->where('is_enabled', true)->where('provider', 'hostinger')->orderBy('name')->get(),
            'comailServer' => MailServer::comail(),
            'mailPackages' => MailPackage::query()->orderBy('sort')->orderBy('name')->get(),
            'mailCatalog' => $mailBinder->optionsForSite($site),
            'mailboxRequests' => $site->mailboxRequests,
            'cloudflareAccounts' => CloudflareAccounts::enabled(),
            'platformMailDefinitions' => PlatformNotificationCatalog::siteDefinitions(),
            'platformMailNotifications' => $platformMail->notificationsFor($site),
        ]);
    }
}

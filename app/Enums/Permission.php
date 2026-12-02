<?php

namespace App\Enums;

/**
 * Permissions des espaces web, regroupées par menu (maquettes et § 7 à 9 du CDC).
 */
enum Permission: string
{
    // Console ACCES EVENT
    case PlatformDashboard = 'platform.dashboard';
    case EventsManage = 'events.manage';
    case CompaniesManage = 'companies.manage';
    case PromotersManage = 'promoters.manage';
    case PassesManage = 'passes.manage';
    case PayoutsManage = 'payouts.manage';
    case UsersManage = 'users.manage';
    case AuditView = 'audit.view';

    // Console : consultation seule et équipes ACCES TRANS (direction commerciale, direction technique, centre d'appel)
    case EventsView = 'events.view';
    case PromotersView = 'promoters.view';
    case PayoutsView = 'payouts.view';
    case PlatformSalesView = 'platform-sales.view';
    case OperationsSupervise = 'operations.supervise';
    case CallCenterAccess = 'call-center.access';
    case MobileUsersView = 'mobile-users.view';
    /** Modifier, suspendre, réactiver ou supprimer un utilisateur des apps mobiles. */
    case MobileUsersManage = 'mobile-users.manage';

    // Espace compagnie : Direction commerciale
    case SalesView = 'sales.view';
    case ProposedEventsRespond = 'proposed-events.respond';
    case PricingView = 'pricing.view';
    case DemandView = 'demand.view';
    case CompanyPayoutsView = 'company-payouts.view';
    case ReportsView = 'reports.view';
    case ProposedEventsView = 'proposed-events.view';

    // Espace compagnie : Direction qualité
    case QualityView = 'quality.view';
    case ComplaintsManage = 'complaints.manage';

    // Espace compagnie : Exploitation
    case OperationsManage = 'operations.manage';
    case FleetManage = 'fleet.manage';
    case StaffManage = 'staff.manage';
    case BreakdownsManage = 'breakdowns.manage';
    case TechTeamsManage = 'tech-teams.manage';
    case DevicesManage = 'devices.manage';

    // Espace compagnie : consultation seule (Direction générale) et administration de l'équipe
    case OperationsView = 'operations.view';
    case FleetView = 'fleet.view';
    case StaffView = 'staff.view';
    case BreakdownsView = 'breakdowns.view';
    case TechTeamsView = 'tech-teams.view';
    case DevicesView = 'devices.view';
    case CompanyTeamManage = 'company-team.manage';

    // Espace promoteur
    case EventTracking = 'event.tracking';
    case PromoterMessagesSend = 'promoter-messages.send';
    case PromoKitView = 'promo-kit.view';
    case PromoterTeamManage = 'promoter-team.manage';
    case EventRequestsSubmit = 'event-requests.submit';
}

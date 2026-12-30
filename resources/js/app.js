import Alpine from 'alpinejs';
import Sortable from 'sortablejs';
import './crm-datepicker';
import './crm-monthpicker';
import './crm-timepicker';
import './crm-select';
import './crm-bulk';
import { lockBodyScroll, unlockBodyScroll } from './body-scroll-lock';
import registerPresence from './presence';
import registerConflict from './conflict';
import registerNotifications from './notifications';
import registerAnnouncements from './announcements';
import registerSync from './crm-sync';
import registerToasts from './toast';
import registerSalesDailyReminder from './sales-daily-reminder';
import registerSalesAttendance from './sales-attendance';
import registerComments from './comments';
import registerCrmShell from './crm-shell';
import registerCrmModal from './crm-modal';
import registerSalesPocketbook from './sales-pocketbook';
import registerSalesLeadDetailStage from './sales-lead-detail-stage';
import registerSalesAgendaPaper from './sales-agenda-paper';
import registerSalesAgendaWorkspace from './sales-agenda-workspace';
import registerSalesAgendaDetail from './sales-agenda-detail';
import registerSalesPocketbookOnboarding from './sales-pocketbook-onboarding';
import registerSalesPocketbookTour from './sales-pocketbook-tour';
import registerPwa from './pwa';
import registerDanaTalangan from './dana-talangan';
import registerHorizontalTabs from './horizontal-tabs';
import registerSupervisorSalesPanel from './supervisor-sales-panel';
import registerTeamDatePicker from './team-date-picker';
import registerAdminUserCreation from './admin-user-creation';
import registerConsumerWorkspace from './consumer-workspace';
import organizationWorkspace from './organization-workspace';

window.Alpine = Alpine;

// Stamp the running bundle so devices stuck on an old service-worker cache can
// be identified without opening devtools. Bump the number whenever rebuilt
// assets must reach cached clients under a fresh filename.
window.OASIS_ASSET_BUILD = 2;
window.Sortable = Sortable;
window.oasisBodyScroll = { lock: lockBodyScroll, unlock: unlockBodyScroll };

registerPresence(Alpine);
registerConflict(Alpine);
registerNotifications(Alpine);
registerAnnouncements(Alpine);
registerSync(Alpine);
registerToasts(Alpine);
registerSalesDailyReminder(Alpine);
registerSalesAttendance(Alpine);
registerComments(Alpine);
registerCrmShell(Alpine);
registerCrmModal(Alpine);
registerSalesPocketbook(Alpine);
registerSalesLeadDetailStage(Alpine);
registerSalesAgendaPaper();
registerSalesAgendaWorkspace(Alpine);
registerSalesAgendaDetail();
registerSalesPocketbookOnboarding(Alpine);
registerSalesPocketbookTour(Alpine);
registerPwa(Alpine);
registerDanaTalangan(Alpine);
registerHorizontalTabs();
registerAdminUserCreation(Alpine);
registerSupervisorSalesPanel();
registerTeamDatePicker();
registerConsumerWorkspace(Alpine);
Alpine.data('organizationWorkspace', organizationWorkspace);

Alpine.start();

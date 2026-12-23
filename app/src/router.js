import TicketList from './pages/TicketList.vue';
import TicketCreate from './pages/TicketCreate.vue';
import TicketDetail from './pages/TicketDetail.vue';
import TicketEdit from './pages/TicketEdit.vue';
import TicketRevision from './pages/TicketRevision.vue';
import ApprovalCenter from './pages/ApprovalCenter.vue';
import ApprovalChainList from './pages/ApprovalChainList.vue';
import ApprovalChainEditor from './pages/ApprovalChainEditor.vue';
import FormBuilderPage from './pages/FormBuilderPage.vue';
import SurveyBuilderPage from './pages/SurveyBuilderPage.vue';
import SurveyResponses from './pages/SurveyResponses.vue';
import SurveyPage from './pages/SurveyPage.vue';
import MessagesPage from './pages/MessagesPage.vue';
import TagRulesPage from './pages/TagRulesPage.vue';
import StaffPage from './pages/StaffPage.vue';
import TicketHeaven from './pages/TicketHeaven.vue';
import LoginPage from './pages/LoginPage.vue';
import TicketPublicView from './pages/TicketPublicView.vue';

const config = window.rcmiTickets || {};
const isPublic = !config.isLoggedIn;

export const routes = [
    { path: '/', name: 'ticket-list', component: TicketList },
    { path: '/create', name: 'ticket-create', component: TicketCreate },
    { path: '/ticket/:id', name: 'ticket-detail', component: TicketDetail, props: true },
    { path: '/ticket/:id/edit', name: 'ticket-edit', component: TicketEdit, props: true },
    { path: '/revision/:id', name: 'ticket-revision', component: TicketRevision, props: true },
    { path: '/approvals', name: 'approval-center', component: ApprovalCenter },
    { path: '/approval-edit', name: 'approval-chain-list', component: ApprovalChainList },
    { path: '/approval-edit/:id', name: 'approval-chain-editor', component: ApprovalChainEditor, props: true },
    { path: '/form-builder', name: 'form-builder', component: FormBuilderPage },
    { path: '/survey-builder', name: 'survey-builder', component: SurveyBuilderPage },
    { path: '/survey-responses', name: 'survey-responses', component: SurveyResponses },
    { path: '/survey/:id', name: 'survey', component: SurveyPage, props: true },
    { path: '/messages', name: 'messages', component: MessagesPage },
    { path: '/tag-rules', name: 'tag-rules', component: TagRulesPage },
    { path: '/staff', name: 'staff', component: StaffPage },
    { path: '/ticket-heaven', name: 'ticket-heaven', component: TicketHeaven },
    { path: '/login', name: 'login', component: LoginPage },
    { path: '/ticket/:id/view', name: 'ticket-public-view', component: TicketPublicView, props: true },
];

export function publicGuard(router) {
    // Logged-in user on /login → redirect to ticket list
    if (!isPublic) {
        router.beforeEach((to) => {
            if (to.name === 'login') {
                return { name: 'ticket-list' };
            }
        });
        return;
    }
    // In public mode, /create, /login, /revision, /ticket/:id/view, and the
    // tokenized /survey/:id link are allowed. Any other internal route
    // (e.g. /ticket/:id from an approval email) redirects to /login with a
    // redirect param so the user can sign in and land on the page they
    // originally requested.
    router.beforeEach((to) => {
        if (['ticket-create', 'ticket-revision', 'ticket-public-view', 'survey', 'login'].includes(to.name)) {
            return;
        }
        // Preserve the full path (including query/hash) for post-login redirect
        const redirect = to.fullPath || to.path;
        return { name: 'login', query: { redirect } };
    });
}

import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import AllMemberPreviewControl from './AllMemberPreviewControl';
import LiveChatRoomsDashboard from './LiveChatRoomsDashboard';

export default class LiveChatAdminPageF2 extends ExtensionPage {
    content() {
        return (
            <div className="container">
                <AllMemberPreviewControl />
                <LiveChatRoomsDashboard roomPath="/messages/live/" />
            </div>
        );
    }
}

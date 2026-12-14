import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';

function isEnabledSetting(value) {
    return value === true || value === 1 || value === '1' || value === 'true';
}

/**
 * Owner/admin persistent control for the open-ended all-member Live preview.
 * Uses the dedicated atomic transition endpoint so General operational baseline
 * and all-member preview stay coherent, with no automatic expiration.
 */
export default class AllMemberPreviewControl extends Component {
    oninit(vnode) {
        super.oninit(vnode);
        const settings = app.data?.settings || {};
        this.enabled = isEnabledSetting(settings['flatrate-live-chat.all_member_preview_enabled']);
        const rawGeneral = settings['flatrate-live-chat.general_live_enabled'];
        const masterOn = rawGeneral === undefined || rawGeneral === null || rawGeneral === '' || isEnabledSetting(rawGeneral);
        const rawBaseline = settings['flatrate-live-chat.all_member_preview_general_baseline'];
        const uncleanedOffBaseline =
            !this.enabled && rawBaseline !== undefined && rawBaseline !== null && rawBaseline !== '' && !isEnabledSetting(rawBaseline);
        this.generalOperational = masterOn && !uncleanedOffBaseline;
        this.saving = false;
        this.error = '';
    }

    async toggle() {
        if (this.saving) return;
        const target = !this.enabled;
        this.saving = true;
        this.error = '';
        m.redraw();

        try {
            const payload = await app.request({
                method: 'POST',
                url: `${app.forum.attribute('apiUrl')}/flatrate-live-chat/admin/all-member-preview`,
                body: { enabled: target },
            });
            this.enabled = payload?.allMemberPreviewEnabled === true;
            this.generalOperational = payload?.generalEffectiveOperational === true;
            if (app.data?.settings) {
                app.data.settings['flatrate-live-chat.all_member_preview_enabled'] = this.enabled ? '1' : '0';
                app.data.settings['flatrate-live-chat.general_live_enabled'] = payload?.generalLiveEnabled ? '1' : '0';
            }
            if (typeof this.attrs.onChanged === 'function') {
                this.attrs.onChanged(payload);
            }
        } catch (err) {
            this.error = err?.message || 'Could not update all-member Live preview setting.';
        } finally {
            this.saving = false;
            m.redraw();
        }
    }

    view() {
        return (
            <section className="FlatRateLiveAdminPanel FlatRateLivePreviewControl" style="margin-bottom: 18px;">
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap;">
                    <div>
                        <h3 style="margin: 0 0 4px 0;">All-member Live preview</h3>
                        <p style="margin: 0; opacity: 0.85;">
                            Opens General Live and all 45 canonical Brand Live rooms to eligible signed-in members. No automatic expiry — remains
                            enabled until manually disabled.
                        </p>
                        <small style="display: block; margin-top: 6px;">
                            Status: <strong>{this.enabled ? 'ON' : 'OFF'}</strong>
                            {' · '}
                            General operational: <strong>{this.generalOperational ? 'ON' : 'OFF'}</strong>
                        </small>
                    </div>
                    <div>
                        <Button
                            className={this.enabled ? 'Button Button--danger' : 'Button Button--primary'}
                            loading={this.saving}
                            disabled={this.saving}
                            onclick={() => this.toggle()}
                        >
                            {this.enabled ? 'Disable all-member preview' : 'Enable all-member preview'}
                        </Button>
                    </div>
                </div>
                {this.error ? (
                    <div className="Alert Alert--error" style="margin-top: 10px;">
                        {this.error}
                    </div>
                ) : null}
            </section>
        );
    }
}

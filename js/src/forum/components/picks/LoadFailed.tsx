import app from 'flarum/forum/app';
import Button from 'flarum/common/components/Button';
import type Mithril from 'mithril';
import { refused, type Failure } from './failure';

const t = (key: string) => app.translator.trans('ernestdefoe-picks.lib.messages.' + key);

/** Why a part of the page is missing, and a way to ask again where that can help. */
export default function LoadFailed(failure: Failure, retry: () => void): Mithril.Children {
  if (refused(failure)) {
    return <div className="PicksEmpty">{t(app.session.user ? 'no_permission' : 'members_only')}</div>;
  }

  return (
    <div className="PicksEmpty PicksEmpty--failed" role="alert">
      <p>{t('load_failed')}</p>
      <Button className="Button" icon="fas fa-redo" onclick={retry}>
        {t('try_again')}
      </Button>
    </div>
  );
}

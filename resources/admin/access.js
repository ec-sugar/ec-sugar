import { session } from './session.js';
import { tenantDirectory } from './tenants.js';

// 画面の出し分けの「オーナー」の判定（ADR 0024・0116）。2 つあり、どちらを使うかはサーバーの経路で決まっている:
//   運営のオーナー（isOperatorOwner）: 運営全体の画面・運営のメンバーと権限・運営ダッシュボード・入っている App とテーマ・処理の追跡・
//     ほかのメンバーのアクセスキーとログインの履歴（routes/admin.php の RequireOwner と、サーバーの isOperatorOwner）。店の人（kind: shop）はなれない
//   その店の店のオーナー（isShopOwner）: 店の名前・サンプルの片付け・App のデータを消す・店のメンバー（RequireShopOwner）。
//     運営のオーナーはどの店でも店のオーナー（サーバーの ownsShop と同じ）
// 出し分けは見た目のためだけ。守るのはサーバー（違う人が API を呼んでも 403 で断る）

export function isOperatorOwner() {
    return session.operator?.role === 'owner' && session.operator?.kind !== 'shop';
}

export function isShopOwner(tenant) {
    return isOperatorOwner() || (typeof tenant === 'string' && tenantDirectory.shopOwners[tenant] === true);
}

// 店ごとの権限の名前（画面の言葉。サーバーの ShopInvitations::LEVEL_LABELS と同じ）。上は下を含む: 閲覧 ⊂ 運用 ⊂ 会計 ⊂ 店のオーナー
export const LEVEL_LABELS = { read: '閲覧', operate: '運用', money: '会計', owner: '店のオーナー' };

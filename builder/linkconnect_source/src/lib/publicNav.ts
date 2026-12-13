/** Public site header/footer nav links (OnOff CPA SPA). */
export interface NavLinkItem {
  to: string;
  label: string;
  accent?: 'emerald' | 'cyan';
}

/** 회사소개 드롭다운 하위 메뉴 */
export const companySubItems: NavLinkItem[] = [
  { to: '/about', label: '회사소개' },
  { to: '/affiliate', label: '제휴마케팅이란?' },
  { to: '/about#call-db', label: '콜디비란?' },
  { to: '/notice', label: '공지사항' },
];

/** @deprecated Footer 등 — companySubItems 사용 */
export const companyNavItems = companySubItems;

export function isCompanyNavActive(pathname: string): boolean {
  return companySubItems.some((item) => {
    const path = item.to.split('#')[0] || item.to;
    if (path === '/') return false;
    return pathname === path || pathname.startsWith(`${path}/`);
  });
}

/** 캠페인·프로모션 (이벤트는 메뉴에서 숨김 — /events 직접 접근은 유지) */
export const campaignNavItems: NavLinkItem[] = [
  { to: '/cpa-list', label: 'CPA' },
  { to: '/cps', label: 'CPS' },
];

/** 센터 */
export const centerNavItems: NavLinkItem[] = [
  { to: '/partner', label: '파트너센터', accent: 'emerald' },
  { to: '/advertiser', label: '광고주센터', accent: 'cyan' },
];

/** 관리자 (권한 있을 때만 표시) */
export const adminNavItem: NavLinkItem = {
  to: '/admin',
  label: '관리자센터',
  accent: 'cyan',
};

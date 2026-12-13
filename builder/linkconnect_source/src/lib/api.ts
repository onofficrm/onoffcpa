import { lcPluginUrl } from './urls';

export type ApiErrorBody = {
  ok: false;
  error: string;
  code: string;
  data?: Record<string, unknown>;
};

export type ApiSuccessBody<T> = {
  ok: true;
  data: T;
  meta?: Record<string, unknown>;
};

export class PartnerApiError extends Error {
  code: string;
  status: number;

  constructor(message: string, code: string, status: number) {
    super(message);
    this.name = 'PartnerApiError';
    this.code = code;
    this.status = status;
  }
}

const PARTNER_API_BASE = lcPluginUrl('partner/api');

async function parseJson<T>(response: Response): Promise<T> {
  const text = await response.text();
  if (!text) {
    throw new PartnerApiError('빈 응답입니다.', 'EMPTY_RESPONSE', response.status);
  }

  try {
    return JSON.parse(text) as T;
  } catch {
    throw new PartnerApiError('JSON 파싱에 실패했습니다.', 'INVALID_JSON', response.status);
  }
}

export async function partnerApiGet<T>(endpoint: string, query?: Record<string, string>): Promise<T> {
  const url = new URL(`${PARTNER_API_BASE}/${endpoint}`, window.location.origin);
  if (query) {
    Object.entries(query).forEach(([key, value]) => {
      if (value !== '') {
        url.searchParams.set(key, value);
      }
    });
  }

  const response = await fetch(url.toString(), {
    method: 'GET',
    credentials: 'include',
    headers: {
      Accept: 'application/json',
    },
  });

  const body = await parseJson<ApiSuccessBody<T> | ApiErrorBody>(response);
  if (!body.ok) {
    const errBody = body as ApiErrorBody;
    const err = new PartnerApiError(errBody.error, errBody.code, response.status);
    if (errBody.data?.errors && typeof errBody.data.errors === 'object') {
      (err as PartnerApiError & { fieldErrors?: Record<string, string> }).fieldErrors = errBody.data.errors as Record<string, string>;
    }
    throw err;
  }

  return (body as ApiSuccessBody<T>).data;
}

export async function partnerApiPost<T>(endpoint: string, payload?: Record<string, unknown>): Promise<T> {
  const response = await fetch(`${PARTNER_API_BASE}/${endpoint}`, {
    method: 'POST',
    credentials: 'include',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
    },
    body: payload ? JSON.stringify(payload) : undefined,
  });

  const body = await parseJson<ApiSuccessBody<T> | ApiErrorBody>(response);
  if (!body.ok) {
    const errBody = body as ApiErrorBody;
    const err = new PartnerApiError(errBody.error, errBody.code, response.status);
    if (errBody.data?.errors && typeof errBody.data.errors === 'object') {
      (err as PartnerApiError & { fieldErrors?: Record<string, string> }).fieldErrors = errBody.data.errors as Record<string, string>;
    }
    throw err;
  }

  return (body as ApiSuccessBody<T>).data;
}

export type PartnerProfile = {
  id: number;
  code: string;
  name: string;
  status: string;
  statusLabel: string;
  balance: number;
  entityType?: string;
  entityTypeLabel?: string;
  residentNo?: string;
  companyName?: string;
  businessNumber?: string;
  representativeName?: string;
  companyAddress?: string;
  bankName: string;
  bankAccount: string;
  bankHolder: string;
  createdAt: string;
};

export type PartnerApplyPayload = {
  entityType: 'individual' | 'business';
  residentNo?: string;
  companyName?: string;
  businessNumber?: string;
  representativeName?: string;
  companyAddress?: string;
};

export type PartnerMeResponse = {
  auth: import('./auth').LcAuth;
  partner: PartnerProfile | null;
  dbReady: boolean;
};

export type PartnerCampaign = {
  id: number;
  code: string;
  title: string;
  category: string;
  type: string;
  description: string;
  price: number;
  priceFormatted: string;
  approvalRate: string;
  avgTime: string;
  allowedChannels: string;
  forbiddenChannels: string;
  status: string;
  statusCode: string;
  badge: string;
  recommended: boolean;
  landingUrl: string;
  trackingBaseUrl?: string;
  thumbnailUrl?: string;
  hasPublishedGuide?: boolean;
  /** 관리자 콜디비 활성화된 상품 */
  callEnabled?: boolean;
  campaignType?: 'cpa' | 'cps';
  merchantCode?: string;
  promoUrl?: string;
};

export type PartnerPromoGuideImage = {
  id: number;
  assetId: number;
  originalFilename: string;
  mimeType: string;
  fileSize: number;
  imageTitle: string;
  sortOrder: number;
  downloadUrl: string;
};

export type PartnerPromoGuideConfirmation = {
  confirmed: boolean;
  confirmedAt: string;
  guideUpdatedAt: string;
  guideId: number;
};

export type PartnerPromoGuideDetail = {
  campaign: PartnerCampaign;
  guide: {
    id: number;
    guideId: number;
    campaignId: number;
    promotionPoints: string[];
    recommendedKeywords: string[];
    forbiddenWords: string[];
    precautions: string[];
    validDbRules: string[];
    invalidDbRules: string[];
    approvalType: 'free' | 'first_review' | 'all_review';
    guideStatus: string;
    updatedAt: string;
    publishedAt: string;
    images: PartnerPromoGuideImage[];
  };
  confirmation: PartnerPromoGuideConfirmation;
};

export function fetchPartnerPromoGuide(cpId: number) {
  return partnerApiGet<PartnerPromoGuideDetail>('campaign-guide.php', { cpId: String(cpId) });
}

export function confirmPartnerPromoGuide(cpId: number) {
  return partnerApiPost<{ message: string; confirmation: PartnerPromoGuideConfirmation }>('campaign-guide.php', {
    action: 'confirm',
    cpId,
  });
}

export type PartnerCampaignsResponse = {
  items: PartnerCampaign[];
  categories: string[];
  dbReady: boolean;
};

export function fetchPartnerMe() {
  return partnerApiGet<PartnerMeResponse>('me.php');
}

export function fetchPartnerCampaigns(filters?: { category?: string; q?: string; type?: 'cpa' | 'cps' | 'all' }) {
  return partnerApiGet<PartnerCampaignsResponse>('campaigns.php', {
    category: filters?.category ?? '',
    q: filters?.q ?? '',
    type: filters?.type ?? 'all',
  });
}

export type PartnerLink = {
  id: number;
  code: string;
  campaign: string;
  campaignId: number;
  channel: string;
  subId: string;
  url: string;
  landingUrl?: string;
  referralUrl?: string;
  referralCode?: string;
  referralSource?: string;
  referralWarning?: string;
  trackingBaseUrl?: string;
  clicks: number;
  received: number;
  approved: number;
  canceled: number;
  estRevenue: number;
  confRevenue: number;
  status: string;
  statusCode: string;
  createdAt: string;
};

export type PartnerConversion = {
  id: string;
  cvId: number;
  callLogId?: number;
  isCallLogOnly?: boolean;
  createdAt?: string;
  date: string;
  campaign: string;
  name: string;
  phone: string;
  channel: string;
  source?: string;
  subId: string;
  pageUrl?: string;
  pageHost?: string;
  landingUrl?: string;
  referer?: string;
  ip?: string;
  device?: string;
  linkCode?: string;
  utmSource?: string;
  utmMedium?: string;
  utmCampaign?: string;
  status: string;
  statusCode: string;
  price: number;
  callDuration?: number;
  callResult?: string;
  callResultLabel?: string;
  virtualNumber?: string;
  estRevenue: number;
  confRevenue: number;
  comment: string;
  reason?: string;
  appeal?: string;
  hasAppeal?: boolean;
  callDuration?: number;
  callResult?: string;
  callResultLabel?: string;
  virtualNumber?: string;
};

export type PartnerDashboardEmbed = {
  embedToday: number;
  embedTotal: number;
  embedApproved: number;
  domainLock: boolean;
  domainCount: number;
  hasWidgetKey: boolean;
  topDomains: Array<{ host: string; total: number; today: number }>;
};

export type PartnerDashboardResponse = {
  balance: number;
  balanceFormatted: string;
  summary: {
    total: number;
    pending: number;
    approved: number;
    rejected: number;
    todayReceived: number;
    todayClicks: number;
    estRevenue: number;
    confRevenue: number;
    todayEstRevenue: number;
    callUncreated?: number;
  };
  embed?: PartnerDashboardEmbed;
  chart7d: Array<{ date: string; click: number; db: number; approval: number }>;
  channels: Array<{ channel: string; clicks: number; dbs: number; approved: number; percentage: number }>;
  recent: PartnerConversion[];
};

export function fetchPartnerDashboard() {
  return partnerApiGet<PartnerDashboardResponse>('dashboard.php');
}

export function fetchPartnerLinks() {
  return partnerApiGet<{ items: PartnerLink[]; total: number }>('links.php');
}

export function createPartnerLink(payload: { campaignId: number; channel?: string; subId?: string }) {
  return partnerApiPost<{ message: string; link: PartnerLink | null }>('links.php', payload);
}

/** CPA /r/{code} → /s/{short} 숏링크 (linkId / code / campaignId) */
export function buildPartnerCpaShortlink(
  payload: { linkId: number } | { code: string } | { campaignId: number },
) {
  return partnerApiPost<{
    message: string;
    shortUrl: string;
    promoUrl: string;
    shortCode: string;
    link?: PartnerLink | null;
  }>('links.php', {
    action: 'shortlink',
    ...payload,
  });
}

export function fetchPartnerConversions(filters?: { status?: string; q?: string; rejected?: boolean; source?: string }) {
  return partnerApiGet<{ items: PartnerConversion[]; summary: PartnerDashboardResponse['summary']; total: number }>(
    'conversions.php',
    {
      status: filters?.status ?? '',
      q: filters?.q ?? '',
      rejected: filters?.rejected ? '1' : '',
      source: filters?.source ?? '',
    },
  );
}

async function downloadCsvBlob(url: string, fallbackName: string) {
  const response = await fetch(url, {
    method: 'GET',
    credentials: 'include',
    headers: { Accept: 'text/csv' },
  });
  if (!response.ok) {
    let message = '다운로드에 실패했습니다.';
    try {
      const body = (await response.json()) as ApiErrorBody;
      if (body?.error) message = body.error;
    } catch {
      // ignore non-json error body
    }
    throw new PartnerApiError(message, 'DOWNLOAD_FAILED', response.status);
  }
  const blob = await response.blob();
  const disposition = response.headers.get('Content-Disposition') || '';
  const match = disposition.match(/filename="?([^";]+)"?/i);
  const filename = match?.[1] || fallbackName;
  const objectUrl = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = objectUrl;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(objectUrl);
}

export function downloadPartnerConversionsCsv(filters?: { status?: string; q?: string; rejected?: boolean; source?: string }) {
  const url = new URL(`${PARTNER_API_BASE}/conversions.php`, window.location.origin);
  url.searchParams.set('format', 'csv');
  if (filters?.status) url.searchParams.set('status', filters.status);
  if (filters?.q) url.searchParams.set('q', filters.q);
  if (filters?.source) url.searchParams.set('source', filters.source);
  if (filters?.rejected) url.searchParams.set('rejected', '1');
  return downloadCsvBlob(url.toString(), `partner_conversions_${Date.now()}.csv`);
}

export function applyPartner(payload: PartnerApplyPayload) {
  return partnerApiPost<{ partner: PartnerProfile | null; message: string }>('apply.php', payload);
}

const MERCHANT_API_BASE = lcPluginUrl('merchant/api');

export async function merchantApiGet<T>(endpoint: string, query?: Record<string, string>): Promise<T> {
  const url = new URL(`${MERCHANT_API_BASE}/${endpoint}`, window.location.origin);
  if (query) {
    Object.entries(query).forEach(([key, value]) => {
      if (value !== '') {
        url.searchParams.set(key, value);
      }
    });
  }

  const response = await fetch(url.toString(), {
    method: 'GET',
    credentials: 'include',
    headers: { Accept: 'application/json' },
  });

  const body = await parseJson<ApiSuccessBody<T> | ApiErrorBody>(response);
  if (!body.ok) {
    const errBody = body as ApiErrorBody;
    throw new PartnerApiError(errBody.error, errBody.code, response.status);
  }

  return (body as ApiSuccessBody<T>).data;
}

export async function merchantApiPost<T>(endpoint: string, payload?: Record<string, unknown>): Promise<T> {
  const response = await fetch(`${MERCHANT_API_BASE}/${endpoint}`, {
    method: 'POST',
    credentials: 'include',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
    },
    body: payload ? JSON.stringify(payload) : undefined,
  });

  const body = await parseJson<ApiSuccessBody<T> | ApiErrorBody>(response);
  if (!body.ok) {
    const errBody = body as ApiErrorBody;
    const extra = errBody.data && typeof errBody.data === 'object' ? (errBody.data as Record<string, unknown>) : undefined;
    const err = new PartnerApiError(errBody.error, errBody.code, response.status);
    if (extra?.errors) {
      (err as PartnerApiError & { fieldErrors?: Record<string, string> }).fieldErrors = extra.errors as Record<string, string>;
    }
    throw err;
  }

  return (body as ApiSuccessBody<T>).data;
}

export async function merchantApiPostFormData<T>(endpoint: string, formData: FormData): Promise<T> {
  const response = await fetch(`${MERCHANT_API_BASE}/${endpoint}`, {
    method: 'POST',
    credentials: 'include',
    headers: { Accept: 'application/json' },
    body: formData,
  });

  const body = await parseJson<ApiSuccessBody<T> | ApiErrorBody>(response);
  if (!body.ok) {
    const errBody = body as ApiErrorBody;
    const extra = errBody.data && typeof errBody.data === 'object' ? (errBody.data as Record<string, unknown>) : undefined;
    const err = new PartnerApiError(errBody.error, errBody.code, response.status);
    if (extra?.errors) {
      (err as PartnerApiError & { fieldErrors?: Record<string, string> }).fieldErrors = extra.errors as Record<string, string>;
    }
    throw err;
  }

  return (body as ApiSuccessBody<T>).data;
}

export type MerchantProfile = {
  id: number;
  code: string;
  company: string;
  status: string;
  statusLabel: string;
  balance: number;
  createdAt: string;
};

export type MerchantMeResponse = {
  auth: import('./auth').LcAuth;
  merchant: MerchantProfile | null;
  dbReady: boolean;
};

export type MerchantConversion = {
  id: string;
  cvId: number;
  callLogId?: number;
  isCallLogOnly?: boolean;
  createdAt?: string;
  date: string;
  campaign: string;
  name: string;
  phone: string;
  email: string;
  region: string;
  inquiry: string;
  partner: string;
  status: string;
  statusCode: string;
  price: number;
  comment: string;
  needsAction: boolean;
  channel: string;
  source?: string;
  subId: string;
  pageUrl?: string;
  pageHost?: string;
  qualityScore?: number;
  qualityTags?: string[];
  partnerVisible?: boolean;
  landingUrl?: string;
  referer?: string;
  ip?: string;
  device?: string;
  linkCode?: string;
  utmSource?: string;
  utmMedium?: string;
  utmCampaign?: string;
  approvalCriteria?: string;
  cancelCriteria?: string;
  adminComment?: string;
  partnerPublic?: boolean;
  history?: Array<{ time: string; text: string }>;
  attachmentName?: string;
  attachmentMime?: string;
  attachmentUrl?: string;
  attachmentDownloadUrl?: string;
  attachmentPreviewable?: boolean;
  attachmentStored?: boolean;
  callDuration?: number;
  callResult?: string;
  callResultLabel?: string;
  virtualNumber?: string;
};

export type MerchantDashboardResponse = {
  balance: number;
  balanceFormatted: string;
  summary: {
    pending: number;
    approved: number;
    rejected: number;
    needsAction: number;
    todayReceived: number;
    todaySpend: number;
    todayEmbed?: number;
    embedTotal?: number;
    callUncreated?: number;
  };
  chart7d: Array<{ date: string; db: number; approval: number; cancel: number }>;
  recent: MerchantConversion[];
  pendingAction: number;
};

export function fetchMerchantMe() {
  return merchantApiGet<MerchantMeResponse>('me.php');
}

export function fetchMerchantDashboard() {
  return merchantApiGet<MerchantDashboardResponse>('dashboard.php');
}

export function fetchMerchantConversions(filters?: { status?: string; q?: string; needsAction?: boolean; source?: string }) {
  return merchantApiGet<{ items: MerchantConversion[]; summary: MerchantDashboardResponse['summary']; total: number }>(
    'conversions.php',
    {
      status: filters?.status ?? '',
      q: filters?.q ?? '',
      needs_action: filters?.needsAction ? '1' : '',
      source: filters?.source ?? '',
    },
  );
}

export function downloadMerchantConversionsCsv(filters?: { status?: string; q?: string; needsAction?: boolean; source?: string }) {
  const url = new URL(`${MERCHANT_API_BASE}/conversions.php`, window.location.origin);
  url.searchParams.set('format', 'csv');
  if (filters?.status) url.searchParams.set('status', filters.status);
  if (filters?.q) url.searchParams.set('q', filters.q);
  if (filters?.source) url.searchParams.set('source', filters.source);
  if (filters?.needsAction) url.searchParams.set('needs_action', '1');
  return downloadCsvBlob(url.toString(), `merchant_conversions_${Date.now()}.csv`);
}

export function updateMerchantConversion(payload: {
  action: 'approve' | 'reject';
  cvId: number;
  comment?: string;
  reason?: string;
  qualityScore?: number;
  qualityTags?: string[];
  partnerVisible?: boolean;
}) {
  return merchantApiPost<{ message: string; conversion: MerchantConversion | null; merchant: MerchantProfile | null }>(
    'conversions.php',
    payload,
  );
}

export function applyMerchant() {
  return merchantApiPost<{ merchant: MerchantProfile | null; message: string }>('apply.php');
}

const ADMIN_API_BASE = lcPluginUrl('admin/api');

export async function adminApiGet<T>(endpoint: string, query?: Record<string, string>): Promise<T> {
  const url = new URL(`${ADMIN_API_BASE}/${endpoint}`, window.location.origin);
  if (query) {
    Object.entries(query).forEach(([key, value]) => {
      if (value !== '') {
        url.searchParams.set(key, value);
      }
    });
  }

  const response = await fetch(url.toString(), {
    method: 'GET',
    credentials: 'include',
    headers: { Accept: 'application/json' },
  });

  const body = await parseJson<ApiSuccessBody<T> | ApiErrorBody>(response);
  if (!body.ok) {
    const errBody = body as ApiErrorBody;
    throw new PartnerApiError(errBody.error, errBody.code, response.status);
  }

  return (body as ApiSuccessBody<T>).data;
}

export async function adminApiPost<T>(endpoint: string, payload?: Record<string, unknown>): Promise<T> {
  const response = await fetch(`${ADMIN_API_BASE}/${endpoint}`, {
    method: 'POST',
    credentials: 'include',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
    },
    body: payload ? JSON.stringify(payload) : undefined,
  });

  const body = await parseJson<ApiSuccessBody<T> | ApiErrorBody>(response);
  if (!body.ok) {
    const errBody = body as ApiErrorBody;
    throw new PartnerApiError(errBody.error, errBody.code, response.status);
  }

  return (body as ApiSuccessBody<T>).data;
}

export async function adminApiPostFormData<T>(endpoint: string, formData: FormData): Promise<T> {
  const response = await fetch(`${ADMIN_API_BASE}/${endpoint}`, {
    method: 'POST',
    credentials: 'include',
    headers: { Accept: 'application/json' },
    body: formData,
  });

  const body = await parseJson<ApiSuccessBody<T> | ApiErrorBody>(response);
  if (!body.ok) {
    const errBody = body as ApiErrorBody;
    throw new PartnerApiError(errBody.error, errBody.code, response.status);
  }

  return (body as ApiSuccessBody<T>).data;
}

export type AdminPartner = {
  id: number;
  code: string;
  name: string;
  memberId: string;
  date: string;
  phone?: string;
  email?: string;
  channels?: string;
  entityType?: string;
  entityTypeLabel?: string;
  residentNo?: string;
  companyName?: string;
  businessNumber?: string;
  representativeName?: string;
  companyAddress?: string;
  bankName?: string;
  bankAccount?: string;
  bankHolder?: string;
  bankLabel?: string;
  totalDb: number;
  approvedDb: number;
  canceledDb: number;
  rate: string;
  confirmedProfit: number;
  balance: number;
  status: string;
  statusCode: string;
  adminMemo?: string;
  tags?: string[];
  assignedTo?: string;
  abuseScore?: number;
  reviewScore?: number;
  tier?: string | null;
};

export type AdminMerchant = {
  id: number;
  code: string;
  name: string;
  memberId: string;
  date: string;
  campaigns: number;
  totalDb: number;
  approvedDb: number;
  canceledDb: number;
  rate: string;
  balance: number;
  spend: number;
  status: string;
  statusCode: string;
  adminMemo?: string;
  tags?: string[];
  assignedTo?: string;
  abuseScore?: number;
  reviewScore?: number;
};

export type AdminDashboardResponse = {
  summary: {
    todayReceived: number;
    todayApproved: number;
    todayRejected: number;
    todayRate: number;
    todayRevenue: number;
    todayEmbed?: number;
    pendingDb: number;
    pendingCharge: number;
    pendingPartners: number;
    pendingMerchants: number;
    pendingContracts?: number;
    pendingSettlements?: number;
    pendingInspections?: number;
  };
  chart7d: Array<{ date: string; received: number; approved: number; rejected: number; revenue: number }>;
  recent: AdminConversion[];
  partners: { total: number; active: number; pending: number };
  merchants: { total: number; active: number; pending: number; lowBalance: number };
  campaignTop?: Array<{ name: string; advertiser: string; total: number; approved: number; canceled: number; rate: string; revenue: number; status: string }>;
  partnerTop5?: Array<{ code: string; total: number; approved: number; rate: string; profit: number }>;
  advertiserTop5?: Array<{ name: string; total: number; approved: number; spend: number; balance: number }>;
  recentCancels?: AdminInspection[];
  apiErrors?: Array<{ time: string; name: string; code: string; msg: string; alId?: number }>;
};

export type AdminPendingCharge = {
  id: number;
  date: string;
  merchant: string;
  merchantCode: string;
  mtId: number;
  amount: number;
  memo: string;
  status: string;
};

export type AdminConversion = {
  id: string;
  cvId: number;
  callLogId?: number;
  isCallLogOnly?: boolean;
  createdAt?: string;
  date: string;
  campaign: string;
  partner: string;
  advertiser: string;
  customer: string;
  phone?: string;
  email?: string;
  region?: string;
  inquiry?: string;
  channel?: string;
  source?: string;
  subId?: string;
  pageUrl?: string;
  pageHost?: string;
  landingUrl?: string;
  referer?: string;
  ip?: string;
  device?: string;
  linkCode?: string;
  userAgent?: string;
  abuseScore?: number;
  isDuplicate?: boolean;
  utmSource?: string;
  utmMedium?: string;
  utmCampaign?: string;
  status: string;
  statusCode: string;
  price: number;
  attachmentName?: string;
  attachmentMime?: string;
  attachmentStored?: boolean;
};

export function fetchAdminMe() {
  return adminApiGet<{ auth: import('./auth').LcAuth; dbReady: boolean }>('me.php');
}

export function fetchAdminDashboard() {
  return adminApiGet<AdminDashboardResponse>('dashboard.php');
}

export function fetchAdminPartners(filters?: { status?: string; q?: string }) {
  return adminApiGet<{
    items: AdminPartner[];
    summary: { total: number; active: number; pending: number };
    dbReady: boolean;
  }>('partners.php', {
    status: filters?.status ?? '',
    q: filters?.q ?? '',
  });
}

export function updateAdminPartner(payload: { action: 'activate' | 'suspend' | 'pending'; ptId: number }) {
  return adminApiPost<{ message: string; partner: Pick<AdminPartner, 'id' | 'code' | 'name' | 'status' | 'statusCode'> | null }>(
    'partners.php',
    payload,
  );
}

export function fetchAdminMerchants(filters?: { status?: string; q?: string }) {
  return adminApiGet<{
    items: AdminMerchant[];
    summary: { total: number; active: number; pending: number; lowBalance: number };
    dbReady: boolean;
  }>('merchants.php', {
    status: filters?.status ?? '',
    q: filters?.q ?? '',
  });
}

export function updateAdminMerchant(payload: { action: 'activate' | 'suspend' | 'pending'; mtId: number }) {
  return adminApiPost<{ message: string; merchant: Pick<AdminMerchant, 'id' | 'code' | 'name' | 'status' | 'statusCode'> | null }>(
    'merchants.php',
    payload,
  );
}

export type ImpersonateState = {
  active: boolean;
  type: string | null;
  id: number | null;
  label: string;
};

export function viewAsPartner(ptId: number) {
  return adminApiPost<{ message: string; impersonate: ImpersonateState; redirect: string }>('impersonate.php', {
    action: 'view_partner',
    ptId,
  });
}

export function viewAsMerchant(mtId: number) {
  return adminApiPost<{ message: string; impersonate: ImpersonateState; redirect: string }>('impersonate.php', {
    action: 'view_merchant',
    mtId,
  });
}

export function exitImpersonate() {
  return adminApiPost<{ message: string; impersonate: ImpersonateState; redirect: string }>('impersonate.php', {
    action: 'exit',
  });
}

export type ImpersonateHistoryItem = {
  id: number;
  type: string;
  targetId: number;
  label: string;
  startedAt: string;
  endedAt: string;
};

export function fetchImpersonateHistory() {
  return adminApiGet<{ history: ImpersonateHistoryItem[]; impersonate: ImpersonateState }>('impersonate.php');
}

export type ReviewQueueItem = {
  entityType: string;
  entityId: number;
  code: string;
  name: string;
  status: string;
  reviewScore: number;
  abuseScore?: number;
  tags?: string[];
};

export function fetchAdminReviewQueue() {
  return adminApiGet<{ items: ReviewQueueItem[]; dbReady: boolean }>('ops.php', { view: 'review_queue' });
}

export function saveAdminEntityMeta(payload: {
  entityType: 'partner' | 'merchant';
  entityId: number;
  adminMemo?: string;
  tags?: string[];
  assignedTo?: string;
}) {
  return adminApiPost<{ message: string }>('ops.php', { action: 'save_meta', ...payload });
}

export function bulkAdminPartners(ids: number[], subAction: 'activate' | 'suspend' | 'pending') {
  return adminApiPost<{ message: string; count: number }>('ops.php', { action: 'bulk_partner', ids, subAction });
}

export function bulkAdminMerchants(ids: number[], subAction: 'activate' | 'suspend' | 'pending') {
  return adminApiPost<{ message: string; count: number }>('ops.php', { action: 'bulk_merchant', ids, subAction });
}

export function bulkAdminRewardPay(ids: number[]) {
  return adminApiPost<{ message: string; count: number }>('ops.php', { action: 'bulk_reward_pay', ids });
}

export type CleanupDemoAdminCampaignsResult = {
  message: string;
  dryRun: boolean;
  deleted: Array<{ cpId: number; code: string; name: string }>;
  ended: Array<{ cpId: number; code: string; name: string; reason: string }>;
  skipped: Array<{ cpId: number; code: string; name: string; reason: string }>;
  merchantsSuspended: Array<{ mtId: number; company: string; mbId: string }>;
  removeMerchantIds: number[];
};

export function cleanupDemoAdminCampaigns(dryRun = false) {
  return adminApiPost<CleanupDemoAdminCampaignsResult>('ops.php', {
    action: 'cleanup_demo_admin_campaigns',
    dryRun,
  });
}

export type CleanupMerchantsKeepOnlyResult = {
  message: string;
  dryRun: boolean;
  kept: Array<{ mtId: number; company: string; mbId: string }>;
  removed: Array<{ mtId: number; company: string; mbId: string }>;
  failed: Array<{ mtId: number; company: string; mbId: string; reason: string }>;
};

export function cleanupMerchantsKeepOnly(dryRun = false) {
  return adminApiPost<CleanupMerchantsKeepOnlyResult>('ops.php', {
    action: 'cleanup_merchants_keep_only',
    dryRun,
  });
}

export type EventRoiItem = {
  evId: number;
  code: string;
  title: string;
  status: string;
  participants: number;
  totalDb: number;
  approvedDb: number;
  revenue: number;
  paidRewards: number;
  pendingRewards: number;
  roi: number;
};

export function fetchAdminEventRoi() {
  return adminApiGet<{ items: EventRoiItem[]; summary: { totalReward: number; totalRevenue: number; netRoi: number } }>(
    'events.php',
    { view: 'roi' },
  );
}

export type ChannelReportItem = {
  id: number;
  cvId: number;
  cvCode: string;
  ptId: number;
  partner: string;
  partnerName: string;
  channel: string;
  reason: string;
  status: string;
  adminMemo: string;
  createdAt: string;
};

export function fetchAdminChannelReports(status?: string) {
  return adminApiGet<{ items: ChannelReportItem[]; dbReady: boolean }>('channel_reports.php', { status: status ?? '' });
}

export function updateAdminChannelReport(payload: { action: 'sanction' | 'dismiss' | 'review'; crId: number; memo?: string }) {
  return adminApiPost<{ message: string }>('channel_reports.php', payload);
}

export function reportMerchantChannel(payload: { cvId: number; channel?: string; reason: string }) {
  return merchantApiPost<{ message: string }>('conversions.php', { action: 'report_channel', ...payload });
}

export function fetchSettlementRisk(stId: number) {
  return adminApiGet<{ risk: { score: number; level: string; risks: Array<{ level: string; code: string; message: string }>; blocked: boolean } }>(
    'settlements.php',
    { view: 'risk', stId: String(stId) },
  );
}

export function fetchAdminPendingCharges() {
  return adminApiGet<{ items: AdminPendingCharge[]; pending: number; dbReady: boolean }>('wallet.php');
}

export function updateAdminCharge(payload: { action: 'approve' | 'reject'; wtId: number; memo?: string }) {
  return adminApiPost<{ message: string }>('wallet.php', payload);
}

export function fetchAdminConversions(filters?: { status?: string; source?: string }) {
  return adminApiGet<{
    items: AdminConversion[];
    summary: { todayReceived: number; approved: number; rejected: number; pending: number; callUncreated?: number };
    total: number;
    dbReady: boolean;
  }>('conversions.php', {
    status: filters?.status ?? '',
    source: filters?.source ?? '',
  });
}

export function downloadAdminConversionsCsv(filters?: { status?: string; source?: string }) {
  const url = new URL(`${ADMIN_API_BASE}/conversions.php`, window.location.origin);
  url.searchParams.set('format', 'csv');
  if (filters?.status) url.searchParams.set('status', filters.status);
  if (filters?.source) url.searchParams.set('source', filters.source);
  return downloadCsvBlob(url.toString(), `conversions_${Date.now()}.csv`);
}


export type AdminCampaignPromoGuideSummary = {
  exists: boolean;
  guideId?: number;
  status?: string;
  statusLabel?: string;
  hasPoints?: boolean;
  keywordCount?: number;
  forbiddenCount?: number;
  imageCount?: number;
  updatedAt?: string;
  publishedAt?: string;
  revisionReason?: string;
};

export type AdminCampaign = {
  id: number;
  code: string;
  name: string;
  advertiser: string;
  mtId: number;
  category: string;
  type: string;
  partnerPrice: number;
  partnerPriceLabel?: string;
  advertiserPrice: number;
  margin: number;
  totalDb: number;
  approvedDb: number;
  canceledDb: number;
  spend: number;
  rate: string;
  cancelRate: string;
  status: string;
  statusCode: string;
  lowBalance: boolean;
  platformOwned?: boolean;
  settlementMode?: string;
  platformService?: string;
  description: string;
  approvalRate: string;
  avgTime: string;
  allowedChannels: string;
  forbiddenChannels: string;
  landingUrl: string;
  trackingBaseUrl?: string;
  badge: string;
  recommended: boolean;
  promoGuide?: AdminCampaignPromoGuideSummary;
  thumbnailUrl?: string;
};

export type AdminPromoGuideDetail = {
  exists: boolean;
  guideId?: number;
  campaignId?: number;
  campaignName?: string;
  campaignStatus?: string;
  promotionPoints?: string[];
  recommendedKeywords?: string[];
  forbiddenWords?: string[];
  precautions?: string[];
  validDbRules?: string[];
  invalidDbRules?: string[];
  approvalType?: 'free' | 'first_review' | 'all_review';
  guideStatus?: string;
  guideStatusLabel?: string;
  revisionReason?: string;
  createdAt?: string;
  updatedAt?: string;
  publishedAt?: string;
  images?: Array<{
    id: number;
    assetId: number;
    originalFilename: string;
    mimeType: string;
    fileSize: number;
    imageTitle: string;
    sortOrder: number;
    downloadUrl: string;
  }>;
};

export type AdminPromoGuideLog = {
  id: number;
  guideId: number;
  campaignId: number;
  actorType: string;
  actorId: string;
  fromStatus: string;
  fromStatusLabel: string;
  toStatus: string;
  toStatusLabel: string;
  summary: string;
  revisionReason: string;
  createdAt: string;
};


export type AdminEmbedPartnerItem = {
  ptId: number;
  code: string;
  name: string;
  status: string;
  domains: string[];
  domainLock: boolean;
  hasWidgetKey?: boolean;
  embedTotal: number;
  embedToday: number;
  activeLinks: number;
};

export type EmbedStatsDomainRow = {
  host: string;
  total: number;
  today: number;
};

export type EmbedStatsDailyRow = {
  date: string;
  label: string;
  count: number;
};

export type AdminEmbedPartnerOptions = {
  accent?: string;
  title?: string;
  submitLabel?: string;
  buttonLabel?: string;
  callLabel?: string;
  successMessage?: string;
  successRedirectUrl?: string;
  trackConversion?: boolean;
  conversionEventName?: string;
  showRegion?: boolean;
  showInquiry?: boolean;
  privacyText?: string;
  requireWidgetKey?: boolean;
};

export type AdminEmbedPartnerDetail = AdminEmbedPartnerItem & {
  scriptUrl?: string;
  brandName?: string;
  widgetKey?: string;
  options?: AdminEmbedPartnerOptions;
  embedApproved?: number;
  statsDays?: number;
  byDomain?: EmbedStatsDomainRow[];
  daily?: EmbedStatsDailyRow[];
  links: Array<{
    id: number;
    code: string;
    campaign: string;
    channel: string;
    subId: string;
    snippets: { form: string; button: string; phone: string };
  }>;
};

export function fetchAdminEmbedPartners(filters?: { q?: string; scope?: string }) {
  return adminApiGet<{
    items: AdminEmbedPartnerItem[];
    summary: {
      partners: number;
      domainLocked: number;
      embedTotal: number;
      embedToday: number;
      activeLinks: number;
    };
    dbReady: boolean;
  }>('embed.php', {
    q: filters?.q ?? '',
    scope: filters?.scope ?? '',
  });
}

export function fetchAdminEmbedPartnerDetail(ptId: number) {
  return adminApiGet<AdminEmbedPartnerDetail>('embed.php', { ptId: String(ptId) });
}

export function saveAdminEmbedDomains(payload: { ptId: number; domains: string[] }) {
  return adminApiPost<{
    message: string;
    domains: string[];
    domainLock: boolean;
    partner: AdminEmbedPartnerDetail | null;
  }>('embed.php', {
    action: 'save_domains',
    ...payload,
  });
}

export function saveAdminEmbedOptions(payload: { ptId: number; options: AdminEmbedPartnerOptions }) {
  return adminApiPost<{
    message: string;
    options: AdminEmbedPartnerOptions;
    partner: AdminEmbedPartnerDetail | null;
  }>('embed.php', {
    action: 'save_options',
    ptId: payload.ptId,
    options: payload.options,
  });
}

export function issueAdminEmbedWidgetKey(ptId: number) {
  return adminApiPost<{
    message: string;
    widgetKey: string;
    partner: AdminEmbedPartnerDetail | null;
  }>('embed.php', {
    action: 'issue_widget_key',
    ptId,
  });
}

export function rotateAdminEmbedWidgetKey(ptId: number) {
  return adminApiPost<{
    message: string;
    widgetKey: string;
    partner: AdminEmbedPartnerDetail | null;
  }>('embed.php', {
    action: 'rotate_widget_key',
    ptId,
  });
}

export function fetchAdminPromoGuide(cpId: number) {
  return adminApiGet<AdminPromoGuideDetail>('campaign-guide.php', { cpId: String(cpId) });
}

export function fetchAdminPromoGuideLogs(guideId: number) {
  return adminApiGet<{ items: AdminPromoGuideLog[] }>('campaign-guide.php', {
    guideId: String(guideId),
    logs: '1',
  });
}

export function adminPromoGuideAction(payload: {
  action: 'publish' | 'hide' | 'review' | 'draft' | 'request_revision' | 'create';
  guideId?: number;
  cpId?: number;
  reason?: string;
}) {
  return adminApiPost<{ message: string; guide: AdminPromoGuideDetail | null; created?: boolean }>('campaign-guide.php', payload);
}

export type AdminCampaignSummary = {
  total: number;
  active: number;
  paused: number;
  lowBalance: number;
  platformOwned?: number;
  avgPrice: number;
  avgApproval: number;
};

export function fetchAdminCampaigns(filters?: { status?: string; category?: string; q?: string }) {
  return adminApiGet<{ items: AdminCampaign[]; summary: AdminCampaignSummary; dbReady: boolean }>('campaigns.php', {
    status: filters?.status ?? '',
    category: filters?.category ?? '',
    q: filters?.q ?? '',
  });
}

export function saveAdminCampaign(payload: Record<string, unknown>) {
  return adminApiPost<{ message: string; campaign: AdminCampaign | null }>('campaigns.php', {
    action: payload.cpId ? 'update' : 'create',
    ...payload,
  });
}

export function updateAdminCampaignStatus(payload: { action: 'activate' | 'pause' | 'end' | 'draft'; cpId: number }) {
  return adminApiPost<{ message: string; campaign: AdminCampaign | null }>('campaigns.php', payload);
}

export type MerchantCampaign = {
  id: number;
  code: string;
  name: string;
  type: string;
  status: string;
  statusCode: string;
  cpa: number;
  budget: number;
  spend: number;
  dbCount: number;
  category: string;
};

export type MerchantCampaignSummary = {
  total: number;
  active: number;
  pending: number;
  ended: number;
};

export function fetchMerchantCampaigns(filters?: { status?: string }) {
  return merchantApiGet<{ items: MerchantCampaign[]; summary: MerchantCampaignSummary; dbReady: boolean }>(
    'campaigns.php',
    { status: filters?.status ?? '' },
  );
}

export type MerchantPromoGuideImage = {
  id: number;
  assetId: number;
  originalFilename: string;
  mimeType: string;
  fileSize: number;
  imageTitle: string;
  sortOrder: number;
  downloadUrl: string;
};

export type MerchantPromoGuideLimits = {
  promotion_points: number;
  recommended_keywords: number;
  forbidden_words: number;
  precautions: number;
  valid_db_rules: number;
  invalid_db_rules: number;
  images: number;
};

export type MerchantPromoGuideData = {
  exists: boolean;
  id?: number;
  campaignId?: number;
  campaignName?: string;
  guideId?: number;
  promotionPoints?: string[];
  recommendedKeywords?: string[];
  forbiddenWords?: string[];
  precautions?: string[];
  validDbRules?: string[];
  invalidDbRules?: string[];
  approvalType?: 'free' | 'first_review' | 'all_review';
  guideStatus?: string;
  guideStatusLabel?: string;
  revisionReason?: string;
  createdAt?: string;
  updatedAt?: string;
  publishedAt?: string;
  images?: MerchantPromoGuideImage[];
  limits?: MerchantPromoGuideLimits;
  maxImageBytes?: number;
  skipReview?: boolean;
  csrfToken?: string;
};

export type MerchantPromoGuideSaveResponse = {
  message: string;
  guide: MerchantPromoGuideData | null;
  csrfToken?: string;
};

export function fetchMerchantPromoGuide(cpId: number) {
  return merchantApiGet<MerchantPromoGuideData>('campaign-guide.php', { cpId: String(cpId) });
}

export function saveMerchantPromoGuideDraft(cpId: number, csrfToken: string, payload: Record<string, unknown>) {
  return merchantApiPost<MerchantPromoGuideSaveResponse>('campaign-guide.php', {
    action: 'save_draft',
    cpId,
    csrfToken,
    ...payload,
  });
}

export function updateMerchantPromoGuide(cpId: number, csrfToken: string, payload: Record<string, unknown>) {
  return merchantApiPost<MerchantPromoGuideSaveResponse>('campaign-guide.php', {
    action: 'update',
    cpId,
    csrfToken,
    ...payload,
  });
}

export function submitMerchantPromoGuideReview(cpId: number, csrfToken: string, payload?: Record<string, unknown>) {
  return merchantApiPost<MerchantPromoGuideSaveResponse>('campaign-guide.php', {
    action: 'submit_review',
    cpId,
    csrfToken,
    payload,
  });
}

export function publishMerchantPromoGuide(cpId: number, csrfToken: string, payload?: Record<string, unknown>) {
  return merchantApiPost<MerchantPromoGuideSaveResponse>('campaign-guide.php', {
    action: 'publish',
    cpId,
    csrfToken,
    payload,
  });
}

export function createMerchantPromoGuide(cpId: number, csrfToken: string) {
  return merchantApiPost<MerchantPromoGuideSaveResponse>('campaign-guide.php', {
    action: 'create',
    cpId,
    csrfToken,
  });
}

export function uploadMerchantPromoGuideImage(cpId: number, csrfToken: string, file: File, imageTitle = '') {
  const form = new FormData();
  form.append('action', 'upload');
  form.append('cpId', String(cpId));
  form.append('csrfToken', csrfToken);
  form.append('file', file);
  if (imageTitle) form.append('imageTitle', imageTitle);
  return merchantApiPostFormData<{ message: string; asset: MerchantPromoGuideImage; csrfToken?: string }>(
    'campaign-guide-asset.php',
    form,
  );
}

export function deleteMerchantPromoGuideImage(assetId: number, csrfToken: string) {
  return merchantApiPost<{ message: string; csrfToken?: string }>('campaign-guide-asset.php', {
    action: 'delete',
    assetId,
    csrfToken,
  });
}

export function sortMerchantPromoGuideImages(cpId: number, csrfToken: string, assetIds: number[]) {
  return merchantApiPost<{ message: string; guide: MerchantPromoGuideData | null; csrfToken?: string }>(
    'campaign-guide-asset.php',
    {
      action: 'sort',
      cpId,
      csrfToken,
      assetIds,
    },
  );
}

export function updateMerchantPromoGuideImageTitle(assetId: number, csrfToken: string, imageTitle: string) {
  return merchantApiPost<{ message: string; asset: MerchantPromoGuideImage; csrfToken?: string }>(
    'campaign-guide-asset.php',
    {
      action: 'update_title',
      assetId,
      csrfToken,
      imageTitle,
    },
  );
}

export type MerchantWalletTransaction = {
  id: number;
  date: string;
  type: string;
  typeCode: string;
  amount: number;
  balance: number;
  status: string;
  memo: string;
};

export type MerchantWalletFilters = {
  dateFrom?: string;
  dateTo?: string;
};

export type MerchantWalletResponse = {
  balance: number;
  balanceFormatted: string;
  summary: {
    balance: number;
    monthlyCharge: number;
    monthlySpend: number;
    monthlyAdminDeduct?: number;
    availableBalance: number;
    dateFrom?: string;
    dateTo?: string;
  };
  items: MerchantWalletTransaction[];
  dbReady: boolean;
};

export function fetchMerchantWallet(filters?: MerchantWalletFilters) {
  return merchantApiGet<MerchantWalletResponse>('wallet.php', {
    date_from: filters?.dateFrom ?? '',
    date_to: filters?.dateTo ?? '',
  });
}

export function requestMerchantCharge(payload: { amount: number; memo?: string }) {
  return merchantApiPost<{ message: string }>('wallet.php', payload);
}

const PUBLIC_API_BASE = lcPluginUrl('api');

async function publicApiGet<T>(endpoint: string, query?: Record<string, string>): Promise<T> {
  const url = new URL(`${PUBLIC_API_BASE}/${endpoint}`, window.location.origin);
  if (query) {
    Object.entries(query).forEach(([key, value]) => {
      if (value !== '') {
        url.searchParams.set(key, value);
      }
    });
  }

  const response = await fetch(url.toString(), {
    method: 'GET',
    cache: 'no-store',
    headers: { Accept: 'application/json' },
  });

  const body = await parseJson<ApiSuccessBody<T> | ApiErrorBody>(response);
  if (!body.ok) {
    const errBody = body as ApiErrorBody;
    throw new PartnerApiError(errBody.error, errBody.code, response.status);
  }

  return (body as ApiSuccessBody<T>).data;
}

async function publicApiPost<T>(endpoint: string, payload?: Record<string, unknown>): Promise<T> {
  const response = await fetch(`${PUBLIC_API_BASE}/${endpoint}`, {
    method: 'POST',
    credentials: 'include',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
    },
    body: payload ? JSON.stringify(payload) : undefined,
  });

  const body = await parseJson<ApiSuccessBody<T> | ApiErrorBody>(response);
  if (!body.ok) {
    const errBody = body as ApiErrorBody;
    throw new PartnerApiError(errBody.error, errBody.code, response.status);
  }

  return (body as ApiSuccessBody<T>).data;
}

export type PublicCampaign = PartnerCampaign;

export function fetchPublicCampaigns(filters?: {
  category?: string;
  q?: string;
  type?: string;
  id?: number | string;
  code?: string;
}) {
  return publicApiGet<{ items: PublicCampaign[]; categories: string[]; dbReady: boolean }>('campaigns.php', {
    category: filters?.category ?? '',
    q: filters?.q ?? '',
    type: filters?.type ?? '',
    id: filters?.id != null ? String(filters.id) : '',
    code: filters?.code ?? '',
  });
}

export async function fetchPublicCpaCampaign(codeOrId: string) {
  const key = codeOrId.trim();
  if (!key) {
    throw new Error('캠페인 코드가 없습니다.');
  }
  const byCode = await fetchPublicCampaigns({ type: 'cpa', code: key });
  if (byCode.items[0]) {
    return byCode.items[0];
  }
  if (/^\d+$/.test(key)) {
    const byId = await fetchPublicCampaigns({ type: 'cpa', id: key });
    if (byId.items[0]) {
      return byId.items[0];
    }
  }
  throw new Error('캠페인을 찾을 수 없습니다.');
}

export type PartnerSettlementSummary = {
  balance: number;
  pendingAmount: number;
  availableAmount: number;
  paidTotal: number;
  monthConfirmed: number;
  minAmount: number;
  bankName: string;
  bankAccount: string;
  bankHolder: string;
  coreSettleableAmount?: number;
  cpaAvailableAmount?: number;
  combinedSettleableAmount?: number;
};

export type PartnerCoreEarnings = {
  source: string;
  referredMemberCount: number;
  successfulPaymentTotal: number;
  pendingEarnings: number;
  availableEarnings: number;
  paidEarnings: number;
  totalEarnings: number;
  settlementPayoutEnabled?: boolean;
  commissionHistory?: Array<Record<string, unknown>>;
  referredMembers?: Array<Record<string, unknown>>;
};

export type PartnerSettlementItem = {
  id: number;
  code: string;
  date: string;
  reqAmount: number;
  appAmount: number;
  status: string;
  statusCode: string;
  payDate: string;
  memo: string;
};

export function fetchPartnerSettlements() {
  return partnerApiGet<{
    summary: PartnerSettlementSummary;
    items: PartnerSettlementItem[];
    dbReady: boolean;
    core?: PartnerCoreEarnings | null;
  }>('settlements.php');
}

export function requestPartnerSettlement(payload: {
  amount: number;
  memo?: string;
  bankName?: string;
  bankAccount?: string;
  bankHolder?: string;
  source?: 'core' | 'cpa';
  commissionIds?: string[];
}) {
  return partnerApiPost<{
    message: string;
    settlement?: PartnerSettlementItem | null;
    draft?: Record<string, unknown>;
    summary: PartnerSettlementSummary;
    core?: PartnerCoreEarnings | null;
  }>('settlements.php', payload);
}

export type PartnerAnalyticsSource = 'cpa' | 'cps' | 'embed';

export type PartnerAnalyticsFilters = {
  period?: 7 | 30 | 90;
  dateFrom?: string;
  dateTo?: string;
  source?: PartnerAnalyticsSource;
  linkId?: number;
  lpmId?: number;
  channel?: string;
  linkName?: string;
  compareIds?: number[];
  compareLpmIds?: number[];
};

export type PartnerAnalyticsLinkRow = {
  id: number;
  code: string;
  campaign: string;
  channel: string;
  linkName: string;
  clicks: number;
  received: number;
  approved: number;
  canceled: number;
  convRate: number;
  appRate: number;
  epc: number;
  confRev: number;
};


export type PartnerEmbedCroAnalytics = {
  ready?: boolean;
  counts?: {
    badge_click?: number;
    extra_fields_open?: number;
    sticky_submit?: number;
    success_call_tap?: number;
    db_received?: number;
    db_approved?: number;
  };
  steps?: Array<{
    id: string;
    label: string;
    desc: string;
    count: number;
  }>;
  rates?: {
    extraFromBadge?: number;
    stickyFromExtra?: number;
    dbFromSticky?: number;
    dbFromBadge?: number;
    callFromDb?: number;
  };
  insight?: {
    tone?: 'info' | 'good' | 'warn' | 'tip' | string;
    title?: string;
    body?: string;
  };
  byHost?: Array<{
    host: string;
    total: number;
    badgeClick: number;
    stickySubmit: number;
    successCallTap: number;
  }>;
  byAb?: {
    A?: { total: number; badgeClick: number; stickySubmit: number; successCallTap: number };
    B?: { total: number; badgeClick: number; stickySubmit: number; successCallTap: number };
  };
  daily?: Array<{
    date: string;
    badge: number;
    extra: number;
    sticky: number;
    call: number;
  }>;
};

export type PartnerAnalyticsResponse = {
  source?: PartnerAnalyticsSource;
  summary: {
    totalClicks: number;
    uniqueVisitors: number;
    totalDb: number;
    approvedDb: number;
    rejectedDb: number;
    confRevenue: number;
    avgConvRate: number;
    avgApprovalRate: number;
    epc: number;
  };
  range: {
    dateFrom: string;
    dateTo: string;
    period: number;
  };
  funnel: {
    clicks: number;
    received: number;
    approved: number;
    confirmed: number;
  };
  chart: Array<{ date: string; click: number; db: number; approval: number }>;
  chart7d: Array<{ date: string; click: number; db: number; approval: number }>;
  channels: Array<{ channel: string; clicks: number; dbs: number; approved: number; percentage: number }>;
  linkNames: Array<{ linkName: string; channel: string; clicks: number; dbs: number; approved: number }>;
  links: PartnerAnalyticsLinkRow[];
  cpsLinks?: PartnerAnalyticsLinkRow[];
  compareLinks: PartnerAnalyticsLinkRow[];
  referrers: Array<{ domain: string; clicks: number; percentage: number }>;
  devices: Array<{ device: string; deviceCode: string; clicks: number; percentage: number }>;
  topIps?: Array<{ ip: string; clicks: number; percentage: number }>;
  utmSources?: Array<{ source: string; count: number; percentage: number }>;
  conversionChannels?: Array<{ channel: string; dbs: number; approved: number; percentage: number }>;
  campaigns: Array<{ campaign: string; clicks: number; received: number; approved: number; appRate: string; confRev: number }>;
  filterOptions: {
    links: Array<{ id: number; code: string; campaign: string; channel: string; linkName: string }>;
    channels: string[];
    linkNames: string[];
    cpsLinks?: Array<{ id: number; merchantCode: string; merchantName: string; promoUrl?: string }>;
  };
  cro?: PartnerEmbedCroAnalytics;
  dbReady: boolean;
};

export function fetchPartnerAnalytics(filters?: PartnerAnalyticsFilters) {
  const query: Record<string, string> = {};
  if (filters?.period) query.period = String(filters.period);
  if (filters?.dateFrom) query.dateFrom = filters.dateFrom;
  if (filters?.dateTo) query.dateTo = filters.dateTo;
  if (filters?.source) query.source = filters.source;
  if (filters?.linkId) query.linkId = String(filters.linkId);
  if (filters?.lpmId) query.lpmId = String(filters.lpmId);
  if (filters?.channel) query.channel = filters.channel;
  if (filters?.linkName) query.linkName = filters.linkName;
  if (filters?.compareIds?.length) query.compareIds = filters.compareIds.join(',');
  if (filters?.compareLpmIds?.length) query.compareLpmIds = filters.compareLpmIds.join(',');
  return partnerApiGet<PartnerAnalyticsResponse>('analytics.php', query);
}


export type PartnerReportResponse = {
  summary: {
    estRevenue: number;
    confRevenue: number;
    availableAmount: number;
    rejectedAmount: number;
  };
  breakdown: Array<{ label: string; value: number }>;
  monthly: Array<{ month: string; value: number; pct: number }>;
  campaigns: Array<{ campaign: string; clicks: number; received: number; approved: number; appRate: string; confRev: number }>;
  dbReady: boolean;
};

export function fetchPartnerReport() {
  return partnerApiGet<PartnerReportResponse>('report.php');
}

export type AdminSettlement = {
  id: number;
  code: string;
  date: string;
  partnerCode: string;
  partnerName: string;
  requestAmount: number;
  approvedAmount: number;
  bank: string;
  account: string;
  accountHolder: string;
  status: string;
  statusCode: string;
  memo: string;
};

export type AdminSettlementSummary = {
  pending: number;
  pendingAmount: number;
  todayApproved: number;
  monthPaid: number;
  hold: number;
  rejected: number;
};

export function fetchAdminSettlements(filters?: { status?: string; q?: string }) {
  return adminApiGet<{ items: AdminSettlement[]; summary: AdminSettlementSummary; dbReady: boolean }>('settlements.php', {
    status: filters?.status ?? '',
    q: filters?.q ?? '',
  });
}

export function updateAdminSettlement(payload: { action: 'review' | 'approve' | 'pay' | 'hold' | 'reject'; stId: number; approvedAmount?: number; memo?: string }) {
  return adminApiPost<{ message: string; settlement: AdminSettlement | null; summary: AdminSettlementSummary }>('settlements.php', payload);
}

export type AdminInspection = {
  id: string;
  cvId: number;
  date: string;
  createdAt?: string;
  campaign: string;
  advertiser: string;
  partner: string;
  customer: string;
  phone: string;
  inquiry?: string;
  reason: string;
  comment: string;
  objection: boolean;
  objectionComment: string;
  status: string;
  statusCode: string;
  price: number;
  channel?: string;
  source?: string;
  sourceLabel?: string;
  pageUrl?: string;
  pageHost?: string;
  utmSource?: string;
  utmMedium?: string;
  utmCampaign?: string;
};

export type AdminInspectionSummary = {
  pending: number;
  todayCancel: number;
  confirmed: number;
  restored: number;
  appeals: number;
  cancelRate: number;
};

export function fetchAdminInspections(filters?: { status?: string; q?: string }) {
  return adminApiGet<{ items: AdminInspection[]; summary: AdminInspectionSummary; dbReady: boolean }>('inspections.php', {
    status: filters?.status ?? '',
    q: filters?.q ?? '',
  });
}

export function updateAdminInspection(payload: { action: 'confirm' | 'restore'; cvId: number; memo?: string }) {
  return adminApiPost<{ message: string; conversion: AdminInspection | null; summary: AdminInspectionSummary }>('inspections.php', payload);
}

export type InquiryItem = {
  id: string;
  iqId: number;
  date: string;
  center: string;
  centerCode: string;
  author: string;
  category: string;
  title: string;
  campaign: string;
  cvCode: string;
  status: string;
  statusCode: string;
  replyDate: string;
  content?: string;
  reply?: string;
  adminMemo?: string;
};

export type InquirySummary = {
  total: number;
  waiting: number;
  processing: number;
  closed: number;
  today: number;
};

export function fetchPartnerInquiries() {
  return partnerApiGet<{ summary: InquirySummary; items: InquiryItem[]; dbReady: boolean }>('inquiries.php');
}

export function createPartnerInquiry(payload: { category: string; subject: string; body: string; campaign?: string; cvCode?: string }) {
  return partnerApiPost<{ message: string; item: InquiryItem; summary: InquirySummary }>('inquiries.php', payload);
}

export function fetchMerchantInquiries() {
  return merchantApiGet<{ summary: InquirySummary; items: InquiryItem[]; dbReady: boolean }>('inquiries.php');
}

export function createMerchantInquiry(payload: { category: string; subject: string; body: string; campaign?: string; cvCode?: string }) {
  return merchantApiPost<{ message: string; item: InquiryItem; summary: InquirySummary }>('inquiries.php', payload);
}

export function fetchAdminInquiries(filters?: { center?: string; status?: string; q?: string }) {
  return adminApiGet<{ summary: InquirySummary; items: InquiryItem[]; dbReady: boolean }>('inquiries.php', {
    center: filters?.center ?? '',
    status: filters?.status ?? '',
    q: filters?.q ?? '',
  });
}

export function fetchAdminInquiryDetail(iqId: number) {
  return adminApiGet<{ item: InquiryItem }>('inquiries.php', { id: String(iqId) });
}

export function updateAdminInquiry(payload: { iqId: number; action: 'reply' | 'status' | 'close'; reply?: string; status?: string; adminMemo?: string }) {
  return adminApiPost<{ message: string; item: InquiryItem; summary: InquirySummary }>('inquiries.php', payload);
}

export type AdminMailSettings = {
  emailUse: boolean;
  fromEmail: string;
  fromName: string;
  smtpHost?: string;
  smtpPort?: string;
  ready?: boolean;
  mailer?: boolean;
  fromConfigured?: boolean;
  issues?: string[];
};

export type AdminSettingsData = {
  general: Record<string, string>;
  mail?: AdminMailSettings;
  cpa: Record<string, string | number | boolean>;
  billing: Record<string, string | number>;
  partner: Record<string, string | number | boolean>;
  cancel: Record<string, boolean>;
  api: Record<string, string | number | boolean>;
};

export type AdminSettingsResponse = {
  message: string;
  settings: AdminSettingsData;
  raw: Record<string, string>;
  test?: {
    ok?: boolean;
    message?: string;
    to?: string;
    from?: string;
  };
};

export function fetchAdminSettings() {
  return adminApiGet<{ settings: AdminSettingsData; raw: Record<string, string>; dbReady: boolean }>('settings.php');
}

export function saveAdminSettings(settings: AdminSettingsData | Record<string, unknown>) {
  return adminApiPost<AdminSettingsResponse>('settings.php', { settings });
}

export function resetAdminSettings() {
  return adminApiPost<AdminSettingsResponse>('settings.php', { action: 'reset' });
}

export function sendAdminTestEmail(to?: string) {
  return adminApiPost<AdminSettingsResponse>('settings.php', { action: 'test_email', to: to || '' });
}

export function sendAdminTestAlimtalk(to?: string) {
  return adminApiPost<AdminSettingsResponse>('settings.php', { action: 'test_alimtalk', to: to || '' });
}

export type ApiLogItem = {
  id: string;
  alId: number;
  time: string;
  client: string;
  direction: string;
  endpoint: string;
  extId: string;
  intId: string;
  statusCode: number;
  status: string;
  statusCodeRaw: string;
  error: string;
  requestBody?: string;
  responseBody?: string;
};

export type ApiClientItem = {
  id: number;
  code: string;
  name: string;
  type: string;
  apiKey: string;
  allowedIps: string;
  status: string;
  statusCode: string;
  lastCallAt: string;
};

export type ApiIntegrationSummary = {
  todayTotal: number;
  todaySuccess: number;
  todayFailed: number;
  todayDuplicate: number;
  dbshareTotal: number;
  lastReceiveTime: string;
};

export function fetchAdminIntegrations(filters?: { status?: string; client?: string; q?: string; errors?: boolean }) {
  return adminApiGet<{ summary: ApiIntegrationSummary; clients: ApiClientItem[]; dbshare: ApiClientItem | null; items: ApiLogItem[]; dbReady: boolean }>(
    'integrations.php',
    {
      status: filters?.status ?? '',
      client: filters?.client ?? '',
      q: filters?.q ?? '',
      errors: filters?.errors ? '1' : '',
    },
  );
}

export function fetchAdminIntegrationDetail(alId: number) {
  return adminApiGet<{ item: ApiLogItem }>('integrations.php', { id: String(alId) });
}

export function updateAdminIntegration(payload: { action: string; acId?: number; name?: string; type?: string; allowedIps?: string }) {
  return adminApiPost<{ message: string; client?: ApiClientItem }>('integrations.php', payload);
}

export type PartnerCancelSummary = {
  total: number;
  week: number;
  monthRate: number;
  topReason: string;
  reasons: Array<{ reason: string; count: number; percentage: number }>;
};

export function fetchPartnerCanceledDbs(filters?: { q?: string; source?: string }) {
  return partnerApiGet<{ items: PartnerConversion[]; summary: PartnerDashboardResponse['summary']; cancelSummary: PartnerCancelSummary; total: number }>(
    'conversions.php',
    { rejected: '1', q: filters?.q ?? '', source: filters?.source ?? '' },
  );
}

export function submitPartnerAppeal(payload: { cvId: number; appeal: string }) {
  return partnerApiPost<{ message: string; conversion: PartnerConversion | null }>('conversions.php', { action: 'appeal', ...payload });
}

export type MerchantReportResponse = {
  summary: {
    total: number;
    approved: number;
    rejected: number;
    avgRate: number;
    totalSpend: number;
    avgPrice: number;
  };
  dbChart7d: Array<{ date: string; received: number; approved: number; rejected: number }>;
  spendChart7d: Array<{ date: string; holdSpend: number; confSpend: number; refund: number }>;
  campaigns: Array<{
    id: number;
    name: string;
    total: number;
    approved: number;
    canceled: number;
    approvalRate: number;
    cancelRate: number;
    spend: number;
    avgPrice: number;
    status: string;
  }>;
  partners: Array<{
    code: string;
    name: string;
    total: number;
    approved: number;
    canceled: number;
    approvalRate: number;
    spend: number;
    note: string;
  }>;
  dbReady: boolean;
};

export function fetchMerchantReports() {
  return merchantApiGet<MerchantReportResponse>('reports.php');
}

export type AdminWalletSummary = {
  totalBalance: number;
  totalPending: number;
  todayCharge: number;
  todaySpend: number;
  todayRefund: number;
  lowBalance: number;
};

export type AdminMerchantBalance = {
  id: number;
  name: string;
  code: string;
  balance: number;
  pending: number;
  available: number;
  totalCharged: number;
  totalUsed: number;
  totalRefund: number;
  lastCharged: string;
  status: string;
};

export type AdminWalletTransaction = {
  id: number;
  date: string;
  merchant: string;
  mtId: number;
  type: string;
  typeCode: string;
  dbCode: string;
  campaign: string;
  amount: number;
  balance: number;
  processor: string;
  memo: string;
  status: string;
};

export function fetchAdminWalletSummary() {
  return adminApiGet<{ summary: AdminWalletSummary; items: AdminPendingCharge[]; pending: number; dbReady: boolean }>('wallet.php');
}

export function fetchAdminWalletBalances(q?: string) {
  return adminApiGet<{ items: AdminMerchantBalance[]; summary: AdminWalletSummary; dbReady: boolean }>('wallet.php', {
    view: 'balances',
    q: q ?? '',
  });
}

export function fetchAdminWalletHistory(filters?: { q?: string; type?: string }) {
  return adminApiGet<{ items: AdminWalletTransaction[]; summary: AdminWalletSummary; dbReady: boolean }>('wallet.php', {
    view: 'history',
    q: filters?.q ?? '',
    type: filters?.type ?? '',
  });
}

export function adjustAdminWallet(payload: { mtId: number; type: string; amount: number; memo?: string }) {
  return adminApiPost<{ message: string; summary: AdminWalletSummary }>('wallet.php', { action: 'adjust', ...payload });
}

export type PublicEventSummaryItem = { label: string; value: string; suffix: string; icon: string };
export type PublicEventItem = {
  id: string;
  badges: string[];
  title: string;
  desc: string;
  period: string;
  product: string;
  benefit: string;
  ribbon: string;
};

export type PublicEventPromoCpa = {
  event: string;
  title: string;
  category: string;
  approvalRate: string;
  oldPrice: number;
  price: number;
  bonus: string;
  highlight: boolean;
};

export type PublicRankingItem = {
  rank: number;
  partner: string;
  dbs: number;
  reward: string;
  earnings?: string;
  tone?: string;
};

export type PublicRankingSummary = {
  topDbs: number;
  myRank: number;
  remainingToTop10: number;
  myBonus: string;
  top10BonusHint: string;
};

export type PublicRankingMy = {
  rank: number;
  dbs: number;
  earnings: number;
  remainingToTop10: number;
  bonus: string;
};

export type PublicRankingTier = {
  label: string;
  reward: string;
  tone?: string;
};

export type PublicRanking = {
  summary: PublicRankingSummary;
  top: PublicRankingItem[];
  list: PublicRankingItem[];
  my: PublicRankingMy | null;
  tiers: PublicRankingTier[];
};

export type PublicEventsResponse = {
  summary: PublicEventSummaryItem[];
  items: PublicEventItem[];
  recommendations: Array<Record<string, unknown>>;
  promoCpa: PublicEventPromoCpa[];
  ranking: PublicRanking;
  rankingTop: PublicRankingItem[];
  rankingList: PublicRankingItem[];
  dbReady: boolean;
};

export type PublicEventProgress = {
  joined: boolean;
  current: number;
  target: number;
  pct: number;
  reward: string;
  alert: string;
};

export type PublicEventRule = { text: string; critical: boolean };
export type PublicEventPromoCopy = { title: string; text: string };
export type PublicEventPromoTab = { id: string; label: string; copies: PublicEventPromoCopy[] };

export type PublicEventDetail = PublicEventItem & {
  type: string;
  status: string;
  statusCode: string;
  condition: string;
  campaigns: string;
  products: string[];
  rules: PublicEventRule[];
  promoTabs: PublicEventPromoTab[];
  progress: PublicEventProgress;
  dbReady: boolean;
};

export function fetchPublicEvents(q?: string) {
  return publicApiGet<PublicEventsResponse>('events.php', { q: q ?? '' });
}

export function fetchPublicEventDetail(code: string) {
  return publicApiGet<PublicEventDetail>('events.php', { code });
}

export function joinPartnerEvent(payload: { evCode?: string; evId?: number }) {
  return partnerApiPost<{ message: string; joined: boolean }>('events.php', { action: 'join', ...payload });
}

export type AdminEventReward = {
  id: number;
  evId: number;
  eventCode: string;
  eventTitle: string;
  ptId: number;
  partner: string;
  name: string;
  amount: number;
  status: string;
  condition: string;
  memo: string;
  createdAt: string;
  paidAt: string;
};

export type AdminEventParticipant = {
  id: number;
  evId: number;
  ptId: number;
  partner: string;
  name: string;
  status: string;
  approved: number;
  joinedAt: string;
};

export function fetchAdminEventRewards(filters?: { status?: string; evId?: number }) {
  return adminApiGet<{ items: AdminEventReward[]; dbReady: boolean }>('events.php', {
    view: 'rewards',
    status: filters?.status ?? '',
    evId: String(filters?.evId ?? ''),
  });
}

export function fetchAdminEventParticipants(evId: number) {
  return adminApiGet<{ items: AdminEventParticipant[]; dbReady: boolean }>('events.php', {
    view: 'participants',
    evId: String(evId),
  });
}

export function createAdminEventReward(payload: { evId?: number; ptId: number; amount: number; condition?: string }) {
  return adminApiPost<{ message: string; id: number }>('events.php', { action: 'create_reward', ...payload });
}

export function updateAdminEventReward(payload: { action: 'pay_reward' | 'reject_reward'; erId: number; memo?: string }) {
  return adminApiPost<{ message: string }>('events.php', payload);
}

export function autoAdminEventRankingRewards(period?: string) {
  return adminApiPost<{ message: string; created: number }>('events.php', { action: 'auto_ranking_rewards', period: period ?? '' });
}

export type LcNotificationCenter = 'admin' | 'partner' | 'merchant';

export type LcNotification = {
  id: number;
  center: string;
  userId: number;
  type: string;
  title: string;
  body: string;
  link: string;
  refType: string;
  refId: number;
  read: boolean;
  readAt: string;
  createdAt: string;
};

export function fetchPartnerNotifications() {
  return partnerApiGet<{ items: LcNotification[]; unread: number; total: number }>('notifications.php');
}

export function markPartnerNotificationsRead(id?: number) {
  return partnerApiPost<{ message: string }>('notifications.php', { action: 'read', id: id ?? 0 });
}

export function fetchMerchantNotifications() {
  return merchantApiGet<{ items: LcNotification[]; unread: number; total: number }>('notifications.php');
}

export function markMerchantNotificationsRead(id?: number) {
  return merchantApiPost<{ message: string }>('notifications.php', { action: 'read', id: id ?? 0 });
}

export type MerchantNotifyDbMode = 'realtime' | 'digest' | 'off';

export type MerchantNotificationPrefs = {
  dbReceived: MerchantNotifyDbMode | string;
  lowBalance: boolean;
};

export type MerchantNotificationPrefsResponse = {
  prefs: MerchantNotificationPrefs;
  meta?: Record<string, { label: string; help: string; type: string }>;
  recipient: { email: string; name: string };
  system: {
    ready: boolean;
    mailer: boolean;
    emailUse: boolean;
    fromConfigured: boolean;
    fromEmail: string;
    issues: string[];
  };
  dbReady?: boolean;
  message?: string;
};

export function fetchMerchantNotificationPrefs() {
  return merchantApiGet<MerchantNotificationPrefsResponse>('notification_prefs.php');
}

export function saveMerchantNotificationPrefs(prefs: Partial<MerchantNotificationPrefs>) {
  return merchantApiPost<MerchantNotificationPrefsResponse>('notification_prefs.php', { prefs });
}

export function sendMerchantNotificationTest() {
  return merchantApiPost<MerchantNotificationPrefsResponse>('notification_prefs.php', { action: 'test' });
}

export function fetchAdminNotifications() {
  return adminApiGet<{ items: LcNotification[]; unread: number; total: number }>('notifications.php');
}

export function markAdminNotificationsRead(id?: number) {
  return adminApiPost<{ message: string }>('notifications.php', { action: 'read', id: id ?? 0 });
}

export type AdminLogItem = {
  id: number;
  memberId: string;
  action: string;
  targetType: string;
  targetId: number;
  summary: string;
  payload: Record<string, unknown>;
  ip: string;
  createdAt: string;
};

export function fetchAdminLogs(filters?: { q?: string; action?: string; limit?: number }) {
  return adminApiGet<{ items: AdminLogItem[]; total: number; dbReady: boolean }>('logs.php', {
    q: filters?.q ?? '',
    action: filters?.action ?? '',
    limit: String(filters?.limit ?? 50),
  });
}

export type AdminEventSummary = {
  total: number;
  active: number;
  closing: number;
  scheduled: number;
  ended: number;
};

export type AdminEvent = {
  id: number;
  code: string;
  title: string;
  type: string;
  desc: string;
  period: string;
  product: string;
  benefit: string;
  badges: string[];
  ribbon: string;
  status: string;
  statusCode: string;
  target: string;
  campaigns: string;
  campaignIds: string;
  partners: number;
  received: number;
  approved: number;
  rewardPending: string;
  featured: boolean;
  sort: number;
};

export function fetchAdminEvents(filters?: { q?: string; status?: string }) {
  return adminApiGet<{ items: AdminEvent[]; summary: AdminEventSummary; dbReady: boolean }>('events.php', {
    q: filters?.q ?? '',
    status: filters?.status ?? '',
  });
}

export function saveAdminEvent(payload: Record<string, unknown>) {
  return adminApiPost<{ message: string; event: AdminEvent; summary: AdminEventSummary }>('events.php', payload);
}

export function updateAdminEventStatus(payload: { action: string; evId: number }) {
  return adminApiPost<{ message: string; event: AdminEvent; summary: AdminEventSummary }>('events.php', payload);
}

export type NoticePermissions = {
  canWrite: boolean;
  canEdit: boolean;
  canDelete: boolean;
};

export type NoticeListItem = {
  id: number;
  subject: string;
  author: string;
  memberId: string;
  date: string;
  datetime: string;
  hit: number;
  isNotice: boolean;
  canEdit: boolean;
  canDelete: boolean;
};

export type NoticeDetail = NoticeListItem & {
  contentHtml: string;
  contentPlain: string;
  isHtml: boolean;
  prevId: number;
  nextId: number;
};

export type NoticeListResponse = {
  items: NoticeListItem[];
  total: number;
  page: number;
  totalPages: number;
  perPage: number;
  boardReady: boolean;
  permissions: NoticePermissions;
  boardTitle: string;
};

export function fetchNoticeList(filters?: { page?: number; q?: string; perPage?: number }) {
  return publicApiGet<NoticeListResponse>('notice.php', {
    page: String(filters?.page ?? 1),
    q: filters?.q ?? '',
    perPage: String(filters?.perPage ?? 15),
  });
}

export function fetchNoticeDetail(id: number) {
  return publicApiGet<{ item: NoticeDetail; permissions: NoticePermissions; boardReady: boolean }>('notice.php', {
    id: String(id),
  });
}

export function saveNotice(payload: { subject: string; content: string; isNotice?: boolean; id?: number; action?: string }) {
  return publicApiPost<{ message: string; item: NoticeDetail }>('notice.php', payload);
}

export function deleteNotice(id: number) {
  return publicApiPost<{ message: string }>('notice.php', { action: 'delete', id });
}

export type AiStatus = {
  available: boolean;
  model: string;
  limits: { chat: number; promo: number; summary: number };
  message: string;
};

export type AiPromoCopy = { id: string; label: string; text: string };

export function fetchAiStatus() {
  return publicApiGet<AiStatus>('ai.php');
}

export function sendAiChat(payload: { message: string; history?: Array<{ role: string; text: string }>; context?: Record<string, string> }) {
  return publicApiPost<{ reply: string; fallback: boolean }>('ai.php', { action: 'chat', ...payload });
}

export function generatePartnerPromo(payload: {
  campaignId?: number;
  title?: string;
  category?: string;
  price?: string;
  approvalRate?: string;
  allowedChannels?: string;
  forbiddenChannels?: string;
  channel?: string;
  eventTitle?: string;
}) {
  return partnerApiPost<{ copies: AiPromoCopy[]; fallback: boolean; message?: string }>('ai.php', { action: 'promo', ...payload });
}

export function fetchAdminAiSummary() {
  return adminApiPost<{ summary: string; fallback: boolean }>('ai.php', { action: 'summary' });
}

export function fetchMerchantAiSummary() {
  return merchantApiPost<{ summary: string; fallback: boolean }>('ai.php', { action: 'summary' });
}

export function generateMerchantCampaignPromo(payload: {
  cpId: number;
  title?: string;
  targetAudience?: string;
  category?: string;
}) {
  return merchantApiPost<{ copies: AiPromoCopy[]; fallback: boolean; message?: string }>('ai.php', {
    action: 'promo',
    ...payload,
  });
}

export type AiImageGeneratePayload = {
  mood?: string;
  includeText?: boolean;
  overlayText?: string;
  extra?: string;
};

export function generateMerchantPromoImageAi(
  payload: {
    cpId: number;
    width?: number;
    height?: number;
    imageTitle?: string;
  } & AiImageGeneratePayload,
) {
  return merchantApiPost<{
    message: string;
    asset: {
      id: number;
      downloadUrl: string;
      originalFilename: string;
      imageTitle?: string;
    } | null;
    prompt?: string;
  }>('ai.php', { action: 'generate_promo_image', ...payload });
}

/* ─────────────────────────── 콜디비 (Call DB) ─────────────────────────── */

export type CallNumber = {
  cnId: number;
  number: string;
  provider: string;
  status: string;
  memo: string;
  createdAt: string;
  assignee?: string;
  assignedPartner?: string;
  assignedCampaign?: string;
  partnerPrice?: number;
  advertiserPrice?: number;
  carId?: number;
  ptId?: number;
  cpId?: number;
};

/** 콜디비 번호 표시: 050369821000 → 0503-6982-1000, 앞자리 0 복구 */
export function formatCallPhone(num: string): string {
  let d = String(num || '').replace(/\D/g, '');
  if (/^50[0-9]\d{8}$/.test(d)) d = `0${d}`;
  if (d.length === 12 && d.startsWith('050')) {
    return `${d.slice(0, 4)}-${d.slice(4, 8)}-${d.slice(8)}`;
  }
  if (d.length === 11 && (d.startsWith('010') || d.startsWith('070'))) {
    return `${d.slice(0, 3)}-${d.slice(3, 7)}-${d.slice(7)}`;
  }
  return d || String(num || '');
}

export type CallRequest = {
  carId: number;
  ptId: number;
  partner: string;
  cpId: number;
  campaign: string;
  status: string;
  virtualNumber: string;
  requestMemo: string;
  adminMemo: string;
  createdAt: string;
  processedAt: string;
};

export type CallLog = {
  clogId: number;
  virtualNumber: string;
  caller: string;
  callerMasked?: boolean;
  unmatched?: boolean;
  /** 온오프CPA 자매 사이트 동기화(로컬 파트너·캠페인 미연결) */
  peerSync?: boolean;
  campaign: string;
  partner: string;
  startedAt: string;
  duration: number;
  result: string;
  cvId: number;
  cvStatus?: string;
  cvStatusLabel?: string;
  finalLocked?: boolean;
  canApprove?: boolean;
  canCancel?: boolean;
  hasRecording: boolean;
  recordingUrl?: string;
  recordingRequest?: CallRecordingRequestMeta;
};

export type CallRecordingRequestMeta = {
  crrId: number;
  status: string;
  statusLabel: string;
  canPlay: boolean;
  playUrl: string;
  canRequest: boolean;
};

export type CallRecordingRequestItem = {
  crrId: number;
  clogId: number;
  requesterType: string;
  ptId: number;
  mtId: number;
  status: string;
  statusLabel: string;
  requestMemo: string;
  adminMemo: string;
  originalName: string;
  requestedAt: string;
  processedAt: string;
  virtualNumber: string;
  caller: string;
  campaign: string;
  partner: string;
  merchant: string;
  startedAt: string;
  duration: number;
  callResult: string;
  canPlay: boolean;
  playUrl?: string;
};

export type CallSettings = {
  cpId: number;
  enabled: boolean;
  alias: string;
  forward1: string;
  forward2: string;
  adminEnabled: boolean;
  recordingMode: string;
};

// 관리자
export function fetchAdminCallNumbers(filters?: { status?: string; q?: string }) {
  return adminApiGet<{ items: CallNumber[]; dbReady: boolean }>('call.php', {
    view: 'numbers',
    status: filters?.status ?? '',
    q: filters?.q ?? '',
  });
}

export function fetchAdminCallRequests(status?: string) {
  return adminApiGet<{ items: CallRequest[]; dbReady: boolean }>('call.php', { view: 'requests', status: status ?? '' });
}

export function fetchAdminCallLogs(filters?: { result?: string; unmatched?: boolean }) {
  return adminApiGet<{ items: CallLog[]; dbReady: boolean; canViewUnmaskedUnmatchedCaller?: boolean }>('call.php', {
    view: 'logs',
    result: filters?.result ?? '',
    unmatched: filters?.unmatched ? '1' : '',
  });
}

export function createAdminCallNumber(payload: { number: string; provider?: string; memo?: string }) {
  return adminApiPost<{ message: string; cnId?: number }>('call.php', { action: 'create_number', ...payload });
}

export function createAdminCallNumbersBulk(payload: { numbers: string; memo?: string }) {
  return adminApiPost<{ message: string; created?: number; skipped?: number; errors?: string[] }>('call.php', {
    action: 'create_numbers_bulk',
    ...payload,
  });
}

export function updateAdminCallNumber(payload: {
  cnId: number;
  status?: string;
  memo?: string;
  partnerPrice?: number;
  advertiserPrice?: number;
  price?: number;
}) {
  return adminApiPost<{ message: string }>('call.php', { action: 'update_number', ...payload });
}

export function deleteAdminCallNumber(payload: { cnId: number }) {
  return adminApiPost<{ message: string }>('call.php', { action: 'delete_number', ...payload });
}

export function assignAdminCallRequest(payload: {
  carId: number;
  cnId: number;
  price?: number;
  partnerPrice?: number;
  advertiserPrice?: number;
  adminMemo?: string;
}) {
  return adminApiPost<{ message: string; number?: string }>('call.php', {
    action: 'assign_request',
    ...payload,
    partnerPrice: payload.partnerPrice ?? payload.price,
    advertiserPrice: payload.advertiserPrice,
  });
}

export function rejectAdminCallRequest(payload: { carId: number; adminMemo?: string }) {
  return adminApiPost<{ message: string }>('call.php', { action: 'reject_request', ...payload });
}

export function revokeAdminCallRequest(payload: { carId: number; adminMemo?: string }) {
  return adminApiPost<{ message: string }>('call.php', { action: 'revoke_request', ...payload });
}

export function assignAdminCallDirect(payload: {
  ptId: number;
  cpId: number;
  cnId: number;
  price?: number;
  partnerPrice?: number;
  advertiserPrice?: number;
  adminMemo?: string;
}) {
  return adminApiPost<{ message: string; number?: string }>('call.php', {
    action: 'assign_direct',
    ...payload,
    partnerPrice: payload.partnerPrice ?? payload.price,
    advertiserPrice: payload.advertiserPrice,
  });
}

export type CallLogImportResult = {
  message: string;
  total: number;
  imported: number;
  duplicate: number;
  failed: number;
  unmatched: number;
  items?: Array<{ row: number; virtualNumber: string; ok: boolean; message: string; clogId: number; duplicate?: boolean }>;
  dryRun?: boolean;
  headers?: string[];
  preview?: Array<Record<string, unknown>>;
};

export function importAdminCallLogs(payload: {
  file?: File;
  pasteText?: string;
  dryRun?: boolean;
  skipConversion?: boolean;
}) {
  const pasteText = (payload.pasteText ?? '').trim();
  if (pasteText !== '') {
    return adminApiPost<CallLogImportResult>('call.php', {
      action: 'import_logs',
      pasteText,
      dryRun: payload.dryRun ? 1 : 0,
      skipConversion: payload.skipConversion ? 1 : 0,
    });
  }
  if (!payload.file) {
    return Promise.reject(new Error('붙여넣기 내용 또는 파일이 필요합니다.'));
  }
  const formData = new FormData();
  formData.append('action', 'import_logs');
  formData.append('file', payload.file);
  if (payload.dryRun) formData.append('dryRun', '1');
  if (payload.skipConversion) formData.append('skipConversion', '1');
  return adminApiPostFormData<CallLogImportResult>('call.php', formData);
}

export function rematchAdminCallLogs(payload?: { ensureNumbers?: boolean; onlyUnmatched?: boolean }) {
  return adminApiPost<{
    message: string;
    scanned: number;
    matched: number;
    unchanged: number;
    normalized: number;
    pool?: { ok: boolean; message: string; created: number; exists: number };
    items?: Array<{ clogId: number; virtualNumber: string; ptId: number; cpId: number }>;
  }>('call.php', {
    action: 'rematch_logs',
    ensureNumbers: payload?.ensureNumbers === false ? 0 : 1,
    onlyUnmatched: payload?.onlyUnmatched === false ? 0 : 1,
  });
}

export function fetchAdminCallSettings(cpId: number) {
  return adminApiGet<{ settings: Record<string, unknown> }>('call.php', { view: 'settings', cpId: String(cpId) });
}

export function saveAdminCallSettings(payload: Record<string, unknown> & { cpId: number }) {
  return adminApiPost<{ message: string }>('call.php', { action: 'save_settings', ...payload });
}

export function finalizeAdminConversion(payload: { cvId: number; finalAction: 'approve' | 'reject' | 'lock' | 'unlock'; memo?: string }) {
  return adminApiPost<{ message: string }>('call.php', { action: 'final_status', ...payload });
}

export function fetchAdminCallRecordingRequests(status?: string) {
  return adminApiGet<{ items: CallRecordingRequestItem[]; dbReady: boolean; isSuperAdmin: boolean }>('call.php', {
    view: 'recording_requests',
    status: status ?? '',
  });
}

export function uploadAdminCallRecordingWav(payload: { crrId: number; file: File; adminMemo?: string }) {
  const formData = new FormData();
  formData.append('action', 'upload_recording_wav');
  formData.append('crrId', String(payload.crrId));
  formData.append('wav', payload.file);
  if (payload.adminMemo) formData.append('adminMemo', payload.adminMemo);
  return adminApiPostFormData<{ message: string }>('call.php', formData);
}

export function rejectAdminCallRecordingRequest(payload: { crrId: number; adminMemo?: string }) {
  return adminApiPost<{ message: string }>('call.php', { action: 'reject_recording_request', ...payload });
}

// 광고주
export type MerchantCallCampaign = {
  cpId: number;
  campaign: string;
  code: string;
  enabled: boolean;
  adminEnabled: boolean;
  alias: string;
  forward1: string;
  forward2: string;
  recordingMode: string;
};

export function fetchMerchantCallCampaigns() {
  return merchantApiGet<{ items: MerchantCallCampaign[]; dbReady: boolean }>('call.php', { view: 'campaigns' });
}

export function fetchMerchantCallLogs(filters?: { cpId?: number; virtualNumber?: string }) {
  return merchantApiGet<{ items: CallLog[]; dbReady: boolean }>('call.php', {
    view: 'logs',
    cpId: filters?.cpId != null ? String(filters.cpId) : '',
    virtualNumber: filters?.virtualNumber ?? '',
  });
}

export function saveMerchantCallSettings(payload: { cpId: number; enabled: boolean; alias?: string; forward1?: string; forward2?: string }) {
  return merchantApiPost<{ message: string }>('call.php', { action: 'save_settings', ...payload });
}

export function requestMerchantCallRecording(payload: { clogId: number; memo?: string }) {
  return merchantApiPost<{ message: string; crrId?: number }>('call.php', { action: 'request_recording', ...payload });
}

export function approveMerchantCallConversion(payload: {
  clogId: number;
  comment?: string;
  qualityScore?: number;
  qualityTags?: string[];
  partnerVisible?: boolean;
}) {
  return merchantApiPost<{ message: string; clogId: number; cvId: number }>('call.php', {
    action: 'approve_conversion',
    ...payload,
  });
}

export function cancelMerchantCallConversion(payload: {
  clogId: number;
  reason: string;
  comment?: string;
  partnerVisible?: boolean;
}) {
  return merchantApiPost<{ message: string; clogId: number; cvId: number }>('call.php', {
    action: 'cancel_conversion',
    ...payload,
  });
}

export function toggleMerchantCall(payload: { cpId: number; enabled: boolean }) {
  return merchantApiPost<{ message: string }>('call.php', { action: 'toggle', ...payload });
}

// 파트너
export function fetchPartnerCallRequests() {
  return partnerApiGet<{ items: CallRequest[]; dbReady: boolean }>('call.php', { view: 'requests' });
}

export type PartnerAvailableCallNumber = {
  cnId: number;
  number: string;
  memo: string;
};

export function fetchPartnerAvailableCallNumbers() {
  return partnerApiGet<{ items: PartnerAvailableCallNumber[]; dbReady: boolean }>('call.php', {
    view: 'available_numbers',
  });
}

export function fetchPartnerCallLogs(filters?: { cpId?: number; virtualNumber?: string }) {
  return partnerApiGet<{ items: CallLog[]; dbReady: boolean }>('call.php', {
    view: 'logs',
    cpId: filters?.cpId != null ? String(filters.cpId) : '',
    virtualNumber: filters?.virtualNumber ?? '',
  });
}

export function requestPartnerCallNumber(payload: { cpId: number; cnId?: number; memo?: string }) {
  return partnerApiPost<{ message: string; carId?: number; number?: string }>('call.php', {
    action: payload.cnId ? 'claim' : 'request',
    ...payload,
  });
}

export function claimPartnerCallNumber(payload: { cpId: number; cnId: number; memo?: string }) {
  return partnerApiPost<{ message: string; carId?: number; number?: string }>('call.php', {
    action: 'claim',
    ...payload,
  });
}

export function requestPartnerCallRecording(payload: { clogId: number; memo?: string }) {
  return partnerApiPost<{ message: string; crrId?: number }>('call.php', { action: 'request_recording', ...payload });
}
export type MerchantContractParty = {
  companyName: string;
  representativeName: string;
  businessNumber: string;
  companyAddress: string;
  companyPhone: string;
};

export type MerchantContractForm = {
  companyName: string;
  representativeName: string;
  businessNumber: string;
  companyAddress: string;
  companyPhone: string;
  contactName: string;
  contactPhone: string;
  contactEmail: string;
  signerName: string;
  signerPosition: string;
  signerPhone: string;
  signerEmail: string;
  negotiatedTerms?: string;
  specialClauses?: string;
  entryFee?: string | number;
  dbUnitPrice?: string | number;
  minPrecharge?: string | number;
  step: number;
  agreements: {
    readAll: boolean;
    hasAuthority: boolean;
    electronic: boolean;
    noModify: boolean;
  };
  agreementCheckedAt?: string;
};

export type MerchantContractSummary = {
  id: number;
  advertiserId: number;
  contractCode: string;
  contractVersion: string;
  status: string;
  statusLabel: string;
  companyName: string;
  signerName: string;
  signedAt: string;
  createdAt: string;
  updatedAt: string;
  pdfDownloadUrl: string;
};

export type MerchantContractState = {
  contractVersion: string;
  status: string;
  statusLabel: string;
  isSigned: boolean;
  isApprovalPending: boolean;
  isRejected: boolean;
  rejectionReason?: string;
  canWrite: boolean;
  requiresContract: boolean;
  partyB: MerchantContractParty;
  form: MerchantContractForm;
  contractHtml: string;
  contract: MerchantContractSummary | null;
  documentPreviewUrl: string;
  documentPdfUrl: string;
  signedPdfDownloadUrl: string;
  csrfToken: string;
  hasSignature: boolean;
};

export function fetchMerchantContract() {
  return merchantApiGet<MerchantContractState>('contract.php');
}

export function saveMerchantContractDraft(payload: Record<string, unknown>) {
  return merchantApiPost<{ message: string; contract: MerchantContractSummary | null; state: MerchantContractState }>(
    'contract.php',
    { action: 'draft', ...payload },
  );
}

export function uploadMerchantContractSignature(payload: { csrfToken: string; signatureDataUrl: string }) {
  return merchantApiPost<{ message: string; hasSignature: boolean; state: MerchantContractState }>('contract.php', {
    action: 'signature',
    ...payload,
  });
}

export function validateMerchantContract(payload: Record<string, unknown>) {
  return merchantApiPost<{ message: string; validated: boolean; state: MerchantContractState }>('contract.php', payload);
}

export function signMerchantContract(payload: Record<string, unknown>) {
  return merchantApiPost<{
    message: string;
    alreadySigned: boolean;
    contract: MerchantContractSummary | null;
    state: MerchantContractState;
  }>('contract.php', payload);
}

export type MerchantContractRead = {
  id: number;
  advertiserId: number;
  contractVersion: string;
  status: string;
  statusLabel: string;
  contractCode: string;
  companyName: string;
  representativeName: string;
  businessNumber: string;
  companyAddress: string;
  companyPhone: string;
  signerName: string;
  signerPosition: string;
  signerPhone: string;
  signerEmail: string;
  negotiatedTerms?: string;
  specialClauses?: string;
  entryFee?: string | number;
  dbUnitPrice?: string | number;
  minPrecharge?: string | number;
  signedAt: string;
  signedIp: string;
  userAgent: string;
  createdAt: string;
  pdfHash: string;
  pdfHashMasked: string;
  agreements: Record<string, boolean>;
  agreementCheckedAt: string;
  partyB: MerchantContractParty;
  contractHtml: string;
  signatureUrl: string;
  documentPreviewUrl: string;
  documentPdfUrl: string;
  isReadOnly: boolean;
  isFullySigned: boolean;
  canAddAddendum?: boolean;
  campaignId?: number;
};

export type MerchantContractAddendum = {
  id: number;
  contractId: number;
  advertiserId: number;
  seq: number;
  title: string;
  body: string;
  status: string;
  createdByType: string;
  createdBy: string;
  voidedAt: string;
  voidReason: string;
  createdAt: string;
  updatedAt: string;
};

export type MerchantContractCampaignItem = {
  id: number;
  code: string;
  name: string;
  type: string;
  status: string;
  statusCode: string;
  cpa: number;
  contractViewable?: boolean;
  contractStatusLabel?: string;
};

export type MerchantContractHistoryItem = {
  id: number;
  contractVersion: string;
  contractCode: string;
  status: string;
  statusLabel: string;
  signedAt: string;
  createdAt: string;
  isFullySigned: boolean;
  isCurrentVersion: boolean;
};

export type MerchantContractReadResponse = {
  contract: MerchantContractRead;
  history: MerchantContractHistoryItem[];
  campaigns?: MerchantContractCampaignItem[];
  campaign?: MerchantContractCampaignItem | null;
  addenda?: MerchantContractAddendum[];
  csrfToken?: string;
};

export function fetchMerchantContractRead(options?: { version?: string; cpId?: number } | string) {
  const query: Record<string, string> = { mode: 'read' };
  if (typeof options === 'string') {
    if (options) query.version = options;
  } else if (options) {
    if (options.version) query.version = options.version;
    if (options.cpId && options.cpId > 0) query.cpId = String(options.cpId);
  }
  return merchantApiGet<MerchantContractReadResponse>('contract.php', query);
}

export type AdminContractListItem = {
  id: number;
  advertiserId: number;
  advertiserCode?: string;
  companyName: string;
  representativeName: string;
  businessNumber: string;
  signerName: string;
  contractVersion: string;
  status: string;
  statusLabel: string;
  contractCode: string;
  signedAt: string;
  createdAt: string;
  isFullySigned: boolean;
};

export type AdminContractSummary = {
  total: number;
  signed: number;
  reviewPending: number;
  rejected: number;
  pending: number;
  inProgress: number;
  cancelled: number;
  expired: number;
  renewal: number;
};

export type AdminContractDetail = {
  contract: MerchantContractRead;
  listItem: AdminContractListItem;
  merchant: { id: number; code: string; company: string; status: string } | null;
  companyCompare: Record<string, { contract: string; current: string; changed: boolean }>;
  companySnapshot: Record<string, unknown> | null;
  history: MerchantContractHistoryItem[];
  addenda?: MerchantContractAddendum[];
  statusLogs: Array<{
    id: number;
    adminId: string;
    oldStatus: string;
    newStatus: string;
    oldLabel: string;
    newLabel: string;
    reason: string;
    ip: string;
    userAgent: string;
    createdAt: string;
  }>;
  signLogs: Array<{
    id: number;
    result: string;
    message: string;
    signedAt: string;
    ip: string;
    userAgent: string;
    pdfHash: string;
    createdAt: string;
  }>;
  documentPreviewUrl: string;
  documentPdfUrl: string;
  documentSourceHtml?: string;
  signatureUrl: string;
};

export function fetchAdminContracts(filters?: {
  q?: string;
  status?: string;
  version?: string;
  mtId?: number;
  signedFrom?: string;
  signedTo?: string;
  page?: number;
  limit?: number;
}) {
  return adminApiGet<{
    items: AdminContractListItem[];
    total: number;
    page: number;
    limit: number;
    summary: AdminContractSummary;
    dbReady: boolean;
    currentVersion: string;
    customEnsureAdv0008?: {
      ok?: boolean;
      message?: string;
      skipped?: boolean;
      applied?: boolean;
      mcId?: number;
      contractCode?: string;
    };
  }>('contracts.php', {
    q: filters?.q ?? '',
    status: filters?.status ?? '',
    version: filters?.version ?? '',
    mtId: filters?.mtId ? String(filters.mtId) : '',
    signedFrom: filters?.signedFrom ?? '',
    signedTo: filters?.signedTo ?? '',
    page: filters?.page ? String(filters.page) : '1',
    limit: filters?.limit ? String(filters.limit) : '30',
  });
}

export function fetchAdminContractDetail(mcId: number) {
  return adminApiGet<AdminContractDetail>('contracts.php', { mcId: String(mcId) });
}

export function updateAdminContractStatus(payload: {
  mcId: number;
  action: 'approve' | 'reject' | 'cancel' | 'expire' | 'requireRenewal';
  reason: string;
}) {
  return adminApiPost<{ message: string; detail: AdminContractDetail }>('contracts.php', payload);
}

export function updateAdminContractDocument(payload: { mcId: number; html: string }) {
  return adminApiPost<{ message: string; detail: AdminContractDetail }>('contracts.php', {
    action: 'update_document',
    mcId: payload.mcId,
    html: payload.html,
  });
}

export function addAdminContractAddendum(payload: {
  mcId: number;
  title?: string;
  body: string;
}) {
  return adminApiPost<{ message: string; addendum: MerchantContractAddendum | null; detail: AdminContractDetail }>(
    'contracts.php',
    {
      action: 'add_addendum',
      mcId: payload.mcId,
      title: payload.title ?? '특약사항',
      body: payload.body,
    },
  );
}

export function voidAdminContractAddendum(payload: { addendumId: number; reason?: string }) {
  return adminApiPost<{ message: string; addendum: MerchantContractAddendum | null; detail: AdminContractDetail | null }>(
    'contracts.php',
    {
      action: 'void_addendum',
      addendumId: payload.addendumId,
      reason: payload.reason ?? '',
    },
  );
}

export function addMerchantContractAddendum(payload: {
  csrfToken: string;
  body: string;
  title?: string;
  version?: string;
}) {
  return merchantApiPost<{
    message: string;
    addendum: MerchantContractAddendum | null;
    data: MerchantContractReadResponse | null;
  }>('contract.php', {
    action: 'add_addendum',
    csrfToken: payload.csrfToken,
    body: payload.body,
    title: payload.title ?? '특약사항',
    version: payload.version ?? '',
  });
}

export function seedAdminDemoContract(mtId?: number) {
  return adminApiPost<{ message: string; skipped?: boolean; contractCode?: string; mtId?: number }>('contracts.php', {
    action: 'seed_demo',
    mtId: mtId ?? 0,
  });
}

export function applyAdminCustomContractDocument(payload?: {
  mtId?: number;
  mtCode?: string;
  documentKey?: string;
  force?: boolean;
}) {
  return adminApiPost<{
    message: string;
    skipped?: boolean;
    contractCode?: string;
    mtId?: number;
    mcId?: number;
    detail?: AdminContractDetail | null;
  }>('contracts.php', {
    action: 'apply_custom_document',
    mtId: payload?.mtId ?? 0,
    mtCode: payload?.mtCode ?? 'ADV-0008',
    documentKey: payload?.documentKey ?? 'adv-0008-moduicheolge',
    force: payload?.force ?? true,
  });
}

import React, { useCallback, useEffect, useState } from 'react';
import { AdminLayout } from '../../layouts/AdminLayout';
import { SummaryCard, StatusBadge } from '../../components/admin/AdminShared';
import {
  Briefcase, Activity, PauseCircle, AlertCircle, Percent,
  Search, Download, X, Edit3, Plus, Database, Image, Upload,
  Wand2, Loader2, Copy,
} from 'lucide-react';
import {
  AdminCampaign,
  AdminCampaignSummary,
  AdminMerchant,
  fetchAdminCampaigns,
  fetchAdminMerchants,
  saveAdminCampaign,
  updateAdminCampaignStatus,
  cleanupDemoAdminCampaigns,
} from '../../lib/api';
import {
  generateAdminCampaignThumbnailAi,
  uploadAdminCampaignThumbnail,
} from '../../lib/adminCampaignThumbnailApi';
import { CPA_THUMBNAIL_ASPECT_CLASS, CPA_THUMBNAIL_SPEC, cpaThumbnailHint } from '../../lib/cpaThumbnail';
import { optimizedImageUrl } from '../../lib/optimizedImage';
import { promoGuideStatusLabel, promoGuideStatusStyle } from '../../lib/campaignPromoGuide';
import { AdminCampaignPromoGuidePanel } from '../../components/admin/AdminCampaignPromoGuidePanel';

/** 관리자 CPA/CPS 광고상품 목록·등록 (썸네일은 campaign-thumbnail API) */
const categoryOptions = ['금융', '법률', '병원', '교육', '생활서비스', '렌탈', '기타'];

const statusFilterOptions = [
  { label: '전체 상태', value: '' },
  { label: '운영중', value: 'active' },
  { label: '일시중지', value: 'paused' },
  { label: '종료', value: 'ended' },
  { label: '검수중', value: 'draft' },
  { label: '자체상품', value: 'platform_owned' },
  { label: '광고비 부족', value: 'low_balance' },
];

const emptySummary: AdminCampaignSummary = {
  total: 0,
  active: 0,
  paused: 0,
  lowBalance: 0,
  platformOwned: 0,
  avgPrice: 0,
  avgApproval: 0,
};

type EditForm = {
  id: number;
  code: string;
  name: string;
  mtId: number;
  category: string;
  type: string;
  advertiserPrice: number;
  partnerPrice: number;
  statusCode: string;
  landingUrl: string;
  trackingBaseUrl: string;
  allowedChannels: string;
  forbiddenChannels: string;
  description: string;
  approvalRate: string;
  avgTime: string;
};

function toEditForm(campaign: AdminCampaign | null, isNew = false): EditForm {
  if (!campaign || isNew) {
    return {
      id: 0,
      code: '신규등록',
      name: '',
      mtId: 0,
      category: '',
      type: 'CPA',
      advertiserPrice: 0,
      partnerPrice: 0,
      statusCode: 'draft',
      landingUrl: '',
      trackingBaseUrl: '',
      allowedChannels: '',
      forbiddenChannels: '',
      description: '',
      approvalRate: '',
      avgTime: '',
    };
  }

  return {
    id: campaign.id,
    code: campaign.code,
    name: campaign.name,
    mtId: campaign.mtId,
    category: campaign.category,
    type: campaign.type,
    advertiserPrice: campaign.advertiserPrice,
    partnerPrice: campaign.partnerPrice,
    statusCode: campaign.statusCode,
    landingUrl: campaign.landingUrl,
    trackingBaseUrl: campaign.trackingBaseUrl || '',
    allowedChannels: campaign.allowedChannels,
    forbiddenChannels: campaign.forbiddenChannels,
    description: campaign.description,
    approvalRate: campaign.approvalRate,
    avgTime: campaign.avgTime,
  };
}

export function AdminCampaigns() {
  const [campaigns, setCampaigns] = useState<AdminCampaign[]>([]);
  const [summary, setSummary] = useState<AdminCampaignSummary>(emptySummary);
  const [merchants, setMerchants] = useState<AdminMerchant[]>([]);
  const [selectedCampaign, setSelectedCampaign] = useState<AdminCampaign | null>(null);
  const [editForm, setEditForm] = useState<EditForm | null>(null);
  const [isEditMode, setIsEditMode] = useState(false);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [successMessage, setSuccessMessage] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [categoryFilter, setCategoryFilter] = useState('');
  const [searchQuery, setSearchQuery] = useState('');
  const [guidePanel, setGuidePanel] = useState<AdminCampaign | null>(null);
  const [cleanupRunning, setCleanupRunning] = useState(false);

  const loadCampaigns = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const data = await fetchAdminCampaigns({
        status: statusFilter,
        category: categoryFilter,
        q: searchQuery,
      });
      setCampaigns(data.items);
      setSummary(data.summary);
    } catch (err) {
      setError(err instanceof Error ? err.message : '캠페인을 불러오지 못했습니다.');
    } finally {
      setLoading(false);
    }
  }, [statusFilter, categoryFilter, searchQuery]);

  useEffect(() => {
    loadCampaigns();
  }, [loadCampaigns]);

  useEffect(() => {
    fetchAdminMerchants()
      .then((data) => setMerchants(data.items))
      .catch(() => setMerchants([]));
  }, []);

  const handleRowClick = (campaign: AdminCampaign) => {
    setThumbnailPreview(null);
    setPendingThumbnailFile(null);
    setSelectedCampaign(campaign);
    setEditForm(toEditForm(campaign));
    setIsEditMode(false);
  };

  const fileInputRef = React.useRef<HTMLInputElement>(null);
  const [isGenerating, setIsGenerating] = useState(false);
  const [thumbnailUploading, setThumbnailUploading] = useState(false);
  const [thumbnailPreview, setThumbnailPreview] = useState<string | null>(null);
  const [pendingThumbnailFile, setPendingThumbnailFile] = useState<File | null>(null);

  const thumbnailDisplayUrl =
    thumbnailPreview ||
    (selectedCampaign?.thumbnailUrl
      ? optimizedImageUrl(selectedCampaign.thumbnailUrl, { w: 320, fmt: 'jpeg' })
      : '');

  const applyThumbnailFromServer = (campaign: AdminCampaign | null) => {
    if (!campaign) {
      return;
    }
    setSelectedCampaign(campaign);
    if (editForm) {
      setEditForm(toEditForm(campaign));
    }
    setThumbnailPreview(null);
    setPendingThumbnailFile(null);
    setCampaigns((prev) => prev.map((row) => (row.id === campaign.id ? { ...row, ...campaign } : row)));
  };

  const uploadThumbnailForCampaign = async (cpId: number, file: File) => {
    setThumbnailUploading(true);
    setError('');
    try {
      const result = await uploadAdminCampaignThumbnail(cpId, file);
      applyThumbnailFromServer(result.campaign);
      setSuccessMessage(result.message || '썸네일이 등록되었습니다.');
    } catch (err) {
      setError(err instanceof Error ? err.message : '썸네일 업로드에 실패했습니다.');
      throw err;
    } finally {
      setThumbnailUploading(false);
    }
  };

  const handleAIGenerate = async () => {
    const cpId = editForm?.id || selectedCampaign?.id || 0;
    if (cpId <= 0) {
      setError('AI 썸네일은 광고상품을 먼저 저장한 뒤 사용할 수 있습니다.');
      return;
    }

    setIsGenerating(true);
    setError('');
    try {
      const result = await generateAdminCampaignThumbnailAi({ cpId });
      applyThumbnailFromServer(result.campaign);
      setSuccessMessage(result.message || 'AI 썸네일이 등록되었습니다.');
    } catch (err) {
      setError(err instanceof Error ? err.message : 'AI 썸네일 생성에 실패했습니다.');
    } finally {
      setIsGenerating(false);
    }
  };

  const handleThumbnailClick = () => {
    if (isEditMode && !thumbnailUploading) {
      fileInputRef.current?.click();
    }
  };

  const handleFileChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file || !isEditMode) {
      return;
    }

    const maxBytes = CPA_THUMBNAIL_SPEC.maxMb * 1024 * 1024;
    if (file.size > maxBytes) {
      setError(`파일 크기가 허용 범위를 초과합니다. (최대 ${CPA_THUMBNAIL_SPEC.maxMb}MB)`);
      return;
    }
    if (!/^image\/(jpeg|png|webp)$/i.test(file.type)) {
      setError('JPG, PNG, WEBP 이미지만 업로드할 수 있습니다.');
      return;
    }

    const preview = URL.createObjectURL(file);
    setThumbnailPreview(preview);

    const cpId = editForm?.id || 0;
    if (cpId <= 0) {
      setPendingThumbnailFile(file);
      setSuccessMessage('썸네일을 적용하려면 아래 저장을 눌러 광고상품을 먼저 등록해 주세요.');
      return;
    }

    try {
      await uploadThumbnailForCampaign(cpId, file);
    } catch {
      setThumbnailPreview(null);
    }
  };

  const handleCreateNew = () => {
    const draft = toEditForm(null, true);
    setThumbnailPreview(null);
    setPendingThumbnailFile(null);
    setSelectedCampaign(null);
    setEditForm(draft);
    setIsEditMode(true);
  };

  const handleSave = async () => {
    if (!editForm) {
      return;
    }

    setSaving(true);
    setError('');
    setSuccessMessage('');
    try {
      const result = await saveAdminCampaign({
        cpId: editForm.id || undefined,
        mtId: editForm.mtId,
        name: editForm.name,
        category: editForm.category,
        type: editForm.type,
        advertiserPrice: editForm.advertiserPrice,
        partnerPrice: editForm.partnerPrice,
        statusCode: editForm.statusCode,
        landingUrl: editForm.landingUrl,
        trackingBaseUrl: editForm.trackingBaseUrl.trim(),
        allowedChannels: editForm.allowedChannels,
        forbiddenChannels: editForm.forbiddenChannels,
        description: editForm.description,
        approvalRate: editForm.approvalRate,
        avgTime: editForm.avgTime,
      });

      if (result.campaign) {
        setSelectedCampaign(result.campaign);
        setEditForm(toEditForm(result.campaign));
        setSuccessMessage(
          `${result.message || '저장되었습니다.'} 메인/CPA 목록 노출 단가(파트너): ${result.campaign.partnerPrice.toLocaleString()}원 · 광고주 차감: ${result.campaign.advertiserPrice.toLocaleString()}원`
        );
        if (pendingThumbnailFile && result.campaign.id > 0) {
          const pending = pendingThumbnailFile;
          try {
            await uploadThumbnailForCampaign(result.campaign.id, pending);
          } catch {
            /* 오류 메시지는 uploadThumbnailForCampaign에서 설정 */
          }
        }
      } else {
        setSuccessMessage(result.message || '저장되었습니다.');
      }
      setIsEditMode(false);
      await loadCampaigns();
    } catch (err) {
      setError(err instanceof Error ? err.message : '저장에 실패했습니다.');
    } finally {
      setSaving(false);
    }
  };

  const handleStatusChange = async (action: 'activate' | 'pause' | 'end') => {
    if (!selectedCampaign) {
      return;
    }

    setSaving(true);
    setError('');
    try {
      const result = await updateAdminCampaignStatus({ action, cpId: selectedCampaign.id });
      if (result.campaign) {
        setSelectedCampaign(result.campaign);
        setEditForm(toEditForm(result.campaign));
      }
      await loadCampaigns();
    } catch (err) {
      setError(err instanceof Error ? err.message : '상태 변경에 실패했습니다.');
    } finally {
      setSaving(false);
    }
  };

  const updateEditForm = (patch: Partial<EditForm>) => {
    setEditForm((prev) => (prev ? { ...prev, ...patch } : prev));
  };

  const handleCleanupDemoAdmin = async () => {
    if (
      !window.confirm(
        '데모광고주·admin 광고주의 광고상품을 삭제(또는 종료)하고, 주대성 광고주 상품은 유지합니다. 계속할까요?',
      )
    ) {
      return;
    }
    setCleanupRunning(true);
    setError('');
    setSuccessMessage('');
    try {
      const result = await cleanupDemoAdminCampaigns(false);
      const deleted = result.deleted?.length ?? 0;
      const ended = result.ended?.length ?? 0;
      setSuccessMessage(
        `${result.message} (삭제 ${deleted}건, 종료 ${ended}건)`,
      );
      await loadCampaigns();
    } catch (err) {
      setError(err instanceof Error ? err.message : '데모·admin 정리에 실패했습니다.');
    } finally {
      setCleanupRunning(false);
    }
  };

  return (
    <AdminLayout activeMenu="campaigns" title="광고상품 관리" description="CPA 광고상품의 단가, 운영상태, 승인/취소 기준을 관리하세요.">
      
      <div className="flex flex-wrap justify-end gap-2 mb-6">
        <button
          type="button"
          onClick={handleCleanupDemoAdmin}
          disabled={cleanupRunning}
          className="border border-slate-300 hover:bg-slate-50 text-slate-700 px-4 py-2.5 rounded-xl font-bold text-sm transition-colors flex items-center gap-2 disabled:opacity-60"
        >
          {cleanupRunning ? <Loader2 size={18} className="animate-spin" /> : <Database size={18} />}
          데모·admin 정리
        </button>
        <button 
          onClick={handleCreateNew}
          className="bg-cyan-600 hover:bg-cyan-700 text-white px-5 py-2.5 rounded-xl font-bold text-sm transition-colors shadow-sm flex items-center gap-2"
        >
          <Plus size={18} /> 새 광고상품 등록
        </button>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-4 mb-8">
        <SummaryCard title="전체 광고상품" value={summary.total.toLocaleString()} suffix="개" icon={<Briefcase size={18} />} />
        <SummaryCard title="운영중 상품" value={summary.active.toLocaleString()} suffix="개" color="emerald" highlight icon={<Activity size={18} />} />
        <SummaryCard title="일시중지 상품" value={summary.paused.toLocaleString()} suffix="개" icon={<PauseCircle size={18} />} />
        <SummaryCard title="자체상품(Core)" value={(summary.platformOwned ?? 0).toLocaleString()} suffix="개" color="cyan" highlight icon={<Briefcase size={18} />} />
        <SummaryCard title="광고비 부족 상품" value={summary.lowBalance.toLocaleString()} suffix="개" color="red" highlight icon={<AlertCircle size={18} />} />
        <SummaryCard title="평균 승인율" value={summary.avgApproval.toLocaleString()} suffix="%" color="cyan" highlight icon={<Percent size={18} />} />
      </div>

      {error && (
        <div className="mb-6 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
          {error}
        </div>
      )}

      {successMessage && (
        <div className="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
          {successMessage}
        </div>
      )}

      <div className="grid lg:grid-cols-3 xl:grid-cols-4 gap-6 mb-8">
        <div className={`flex flex-col ${editForm ? 'lg:col-span-2' : 'lg:col-span-3 xl:col-span-4'}`}>
          {/* Filter Area */}
          <div className="bg-white p-5 rounded-2xl border border-slate-200 shadow-sm mb-6 flex flex-col gap-4">
            <div className="flex flex-wrap items-center gap-4">
              <div className="flex-1 min-w-[200px]">
                <div className="relative">
                  <Search className="w-5 h-5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                  <input
                    type="text"
                    placeholder="광고상품명, 광고주명 검색"
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                    className="w-full pl-10 pr-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm focus:outline-none focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500 transition-shadow"
                  />
                </div>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <select
                  value={statusFilter}
                  onChange={(e) => setStatusFilter(e.target.value)}
                  className="px-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm font-medium text-slate-700 outline-none focus:border-cyan-500"
                >
                  {statusFilterOptions.map((option) => (
                    <option key={option.value || 'all'} value={option.value}>{option.label}</option>
                  ))}
                </select>
                <select
                  value={categoryFilter}
                  onChange={(e) => setCategoryFilter(e.target.value)}
                  className="px-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm font-medium text-slate-700 outline-none focus:border-cyan-500"
                >
                  <option value="">카테고리 전체</option>
                  {categoryOptions.map((category) => (
                    <option key={category} value={category}>{category}</option>
                  ))}
                </select>
              </div>
            </div>
          </div>

          {/* Table Area */}
          <div className="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden flex-1 flex flex-col">
            <div className="p-4 border-b border-slate-200 flex justify-between items-center bg-slate-50">
              <div className="text-sm font-medium text-slate-600">총 <strong className="text-cyan-600">{campaigns.length}</strong>개의 상품</div>
              <button className="text-sm font-medium text-slate-600 hover:text-slate-900 bg-white border border-slate-200 px-3 py-1.5 rounded-lg flex items-center gap-1.5 transition-colors shadow-sm">
                <Download size={14} /> 엑셀 다운로드
              </button>
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm text-left">
                <thead className="text-xs text-slate-500 bg-white border-b border-slate-200">
                  <tr>
                    <th className="px-4 py-3 font-medium">상품명/코드</th>
                    <th className="px-4 py-3 font-medium">광고주/유형</th>
                    <th className="px-4 py-3 font-medium text-center">홍보 가이드</th>
                    <th className="px-4 py-3 font-medium text-right">파트너 단가</th>
                    <th className="px-4 py-3 font-medium text-right">광고주 단가/마진</th>
                    <th className="px-4 py-3 font-medium text-right">접수 DB</th>
                    <th className="px-4 py-3 font-medium text-right">승인율/취소율</th>
                    <th className="px-4 py-3 font-medium text-center">상태</th>
                    <th className="px-4 py-3 font-medium text-center">관리</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {loading ? (
                    <tr>
                      <td colSpan={9} className="px-4 py-10 text-center text-slate-500">불러오는 중...</td>
                    </tr>
                  ) : campaigns.length === 0 ? (
                    <tr>
                      <td colSpan={9} className="px-4 py-10 text-center text-slate-500">등록된 광고상품이 없습니다.</td>
                    </tr>
                  ) : campaigns.map((campaign) => {
                    const pg = campaign.promoGuide;
                    const guideStatus = pg?.exists ? (pg.status ?? 'draft') : 'none';
                    return (
                    <tr
                      key={campaign.id}
                      className={`hover:bg-slate-50 transition-colors cursor-pointer ${selectedCampaign?.id === campaign.id ? 'bg-cyan-50/50' : ''}`}
                      onClick={() => handleRowClick(campaign)}
                    >
                      <td className="px-4 py-3 whitespace-nowrap">
                        <div className="font-bold text-slate-900 mb-0.5">{campaign.name}</div>
                        <div className="text-xs text-slate-500 flex items-center gap-1.5">
                          <span>{campaign.code}</span>
                          <span className="w-0.5 h-0.5 bg-slate-300 rounded-full"></span>
                          <span>{campaign.category}</span>
                        </div>
                      </td>
                      <td className="px-4 py-3 whitespace-nowrap">
                        <div className="font-medium text-slate-700 mb-0.5">{campaign.advertiser || (campaign.platformOwned ? 'ONOFFCPA' : '-')}</div>
                        <div className="text-xs font-bold text-cyan-600 bg-cyan-50 px-1.5 py-0.5 rounded inline-block">
                          {campaign.type}{campaign.platformOwned ? ' · Core' : ''}
                        </div>
                      </td>
                      <td className="px-4 py-3 text-center whitespace-nowrap">
                        {pg?.exists ? (
                          <span className={`inline-flex px-2 py-1 rounded-lg text-xs font-bold border ${promoGuideStatusStyle(guideStatus)}`}>
                            {pg.statusLabel || promoGuideStatusLabel(guideStatus)}
                          </span>
                        ) : (
                          <span className="text-xs text-slate-400">미등록</span>
                        )}
                      </td>
                      <td className="px-4 py-3 text-right whitespace-nowrap">
                        <div className="font-bold text-slate-900 text-base">
                          {campaign.partnerPriceLabel || `${campaign.partnerPrice.toLocaleString()}원`}
                        </div>
                        {campaign.platformOwned ? (
                          <div className="text-[11px] text-violet-600 mt-0.5">Core 정산</div>
                        ) : null}
                      </td>
                      <td className="px-4 py-3 text-right whitespace-nowrap">
                        {campaign.platformOwned ? (
                          <>
                            <div className="text-sm font-medium text-slate-500">광고비 차감 없음</div>
                            <div className="text-xs font-bold text-violet-600 mt-0.5">자체상품</div>
                          </>
                        ) : (
                          <>
                            <div className="text-sm font-medium text-slate-600">{campaign.advertiserPrice.toLocaleString()}원</div>
                            <div className="text-xs font-bold text-emerald-600 mt-0.5">+{campaign.margin.toLocaleString()}원</div>
                          </>
                        )}
                      </td>
                      <td className="px-4 py-3 text-right whitespace-nowrap font-medium text-slate-700">
                        {campaign.totalDb.toLocaleString()}건
                      </td>
                      <td className="px-4 py-3 text-right whitespace-nowrap">
                        <div className="font-bold text-slate-900">{campaign.rate}</div>
                        <div className="text-xs text-red-500 mt-0.5">{campaign.cancelRate}</div>
                      </td>
                      <td className="px-4 py-3 text-center whitespace-nowrap">
                        <StatusBadge status={campaign.status} />
                      </td>
                      <td className="px-4 py-3 text-center whitespace-nowrap">
                        <button
                          type="button"
                          onClick={(e) => {
                            e.stopPropagation();
                            setGuidePanel(campaign);
                          }}
                          className="px-3 py-1.5 bg-cyan-50 text-cyan-700 hover:bg-cyan-100 rounded text-xs font-bold transition-colors"
                        >
                          가이드
                        </button>
                      </td>
                    </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </div>
        </div>

        {/* Right Sidebar / Detail Panel */}
        {editForm && (
          <div className="lg:col-span-1 xl:col-span-2 flex flex-col h-[calc(100vh-180px)] sticky top-[100px]">
            <div className="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden flex-1 flex flex-col relative animate-in fade-in slide-in-from-right-4 duration-300">
              <div className="p-4 border-b border-slate-200 bg-slate-50 flex justify-between items-center sticky top-0 z-20">
                <div className="flex items-center gap-3">
                  <h3 className="font-bold text-slate-900 flex items-center gap-2">
                    {isEditMode ? '광고상품 등록/수정' : '광고상품 상세'}
                  </h3>
                  {!isEditMode && selectedCampaign && <StatusBadge status={selectedCampaign.status} />}
                </div>
                <div className="flex items-center gap-2">
                  {!isEditMode && selectedCampaign && (
                    <button
                      onClick={() => setIsEditMode(true)}
                      className="p-1.5 text-slate-500 hover:text-cyan-600 hover:bg-cyan-50 rounded-lg transition-colors"
                    >
                      <Edit3 size={18} />
                    </button>
                  )}
                  <button
                    onClick={() => {
                      setSelectedCampaign(null);
                      setEditForm(null);
                      setIsEditMode(false);
                    }}
                    className="p-1.5 text-slate-400 hover:text-slate-600 hover:bg-slate-100 rounded-lg transition-colors"
                  >
                    <X size={18} />
                  </button>
                </div>
              </div>

              <div className="flex-1 overflow-y-auto p-6 space-y-8 bg-white hide-scrollbar">
                
                {/* Basic Info */}
                <section>
                  <h4 className="text-sm font-bold text-slate-900 mb-4 pb-2 border-b border-slate-100">기본 정보</h4>
                  <div className="grid grid-cols-2 gap-4">
                    
                    <div className="col-span-2">
                      <label className="block text-xs font-medium text-slate-500 mb-1.5">
                        썸네일 이미지
                        <span className="ml-2 font-normal text-slate-400">
                          {cpaThumbnailHint(true)}
                        </span>
                      </label>
                      <div className="flex items-start gap-3">
                        <div
                          className={`w-24 ${CPA_THUMBNAIL_ASPECT_CLASS} rounded-xl border border-slate-200 bg-slate-50 flex items-center justify-center overflow-hidden shrink-0 relative group`}
                          onClick={handleThumbnailClick}
                        >
                          <input type="file" ref={fileInputRef} className="hidden" accept="image/jpeg,image/png,image/webp" onChange={handleFileChange} />
                          {thumbnailDisplayUrl ? (
                            <img src={thumbnailDisplayUrl} alt="Thumbnail" className="w-full h-full object-cover" />
                          ) : (
                            <Image className="w-6 h-6 text-slate-300" />
                          )}
                          {thumbnailUploading && (
                            <div className="absolute inset-0 bg-white/70 flex items-center justify-center">
                              <Loader2 className="w-5 h-5 text-cyan-600 animate-spin" />
                            </div>
                          )}
                          {isEditMode && (
                            <div className="absolute inset-0 bg-slate-900/40 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center cursor-pointer">
                              <Upload className="w-4 h-4 text-white" />
                            </div>
                          )}
                        </div>
                        <div className="flex-1 min-w-0 self-stretch">
                          {isEditMode ? (
                            <div className="flex flex-col gap-1.5 h-full">
                              <div
                                className={`border-2 border-dashed border-slate-200 rounded-xl px-2 py-1.5 flex flex-col items-center justify-center text-center hover:bg-slate-50 hover:border-cyan-300 transition-colors flex-1 ${thumbnailUploading ? 'opacity-60 pointer-events-none' : 'cursor-pointer'}`}
                                onClick={handleThumbnailClick}
                              >
                                <Upload className="w-4 h-4 text-cyan-500 mb-0.5" />
                                <span className="text-xs font-medium text-slate-600">
                                  {thumbnailUploading ? '업로드 중…' : '업로드'}
                                </span>
                              </div>
                              <button
                                type="button"
                                onClick={() => void handleAIGenerate()}
                                disabled={isGenerating || thumbnailUploading}
                                className="bg-indigo-50 hover:bg-indigo-100 border border-indigo-200 text-indigo-700 rounded-xl flex items-center justify-center gap-1.5 text-xs font-bold transition-colors shadow-sm disabled:opacity-50 py-1.5"
                              >
                                {isGenerating ? <Loader2 size={14} className="animate-spin" /> : <Wand2 size={14} />} AI 생성
                              </button>
                            </div>
                          ) : thumbnailDisplayUrl ? (
                            <div className="h-full min-h-[4.5rem] flex items-center text-sm text-slate-600 bg-slate-50 rounded-xl px-4 border border-slate-100">
                              등록된 썸네일이 있습니다. 수정하려면 편집을 눌러 주세요.
                            </div>
                          ) : (
                            <div className="h-full min-h-[4.5rem] flex items-center text-sm text-slate-500 bg-slate-50 rounded-xl px-4 border border-slate-100">
                              등록된 썸네일 이미지가 없습니다.
                            </div>
                          )}
                        </div>
                      </div>
                      {isEditMode && (
                        <p className="mt-1.5 text-[11px] text-slate-400">
                          {CPA_THUMBNAIL_SPEC.formats} · 최대 {CPA_THUMBNAIL_SPEC.maxMb}MB
                        </p>
                      )}
                    </div>

                    <div className="col-span-2">
                      <label className="block text-xs font-medium text-slate-500 mb-1.5">광고상품명</label>
                      <input
                        type="text"
                        value={editForm.name}
                        onChange={(e) => updateEditForm({ name: e.target.value })}
                        disabled={!isEditMode}
                        className={`w-full px-3 py-2 border rounded-xl text-sm ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-50 border-slate-200 text-slate-700'}`}
                        placeholder="광고상품명을 입력하세요"
                      />
                    </div>
                    <div className="col-span-1">
                      <label className="block text-xs font-medium text-slate-500 mb-1.5">광고주</label>
                      <select
                        value={editForm.mtId || ''}
                        onChange={(e) => updateEditForm({ mtId: Number(e.target.value) })}
                        disabled={!isEditMode}
                        className={`w-full px-3 py-2 border rounded-xl text-sm ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-50 border-slate-200 text-slate-700'}`}
                      >
                        <option value="">광고주 선택</option>
                        {merchants.map((merchant) => (
                          <option key={merchant.id} value={merchant.id}>{merchant.name}</option>
                        ))}
                      </select>
                    </div>
                    <div className="col-span-1">
                      <label className="block text-xs font-medium text-slate-500 mb-1.5">광고 유형</label>
                      <select
                        value={editForm.type}
                        onChange={(e) => updateEditForm({ type: e.target.value })}
                        disabled={!isEditMode}
                        className={`w-full px-3 py-2 border rounded-xl text-sm ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-50 border-slate-200 text-slate-700'}`}
                      >
                        <option value="CPA">CPA</option>
                        <option value="CPS">CPS</option>
                      </select>
                    </div>
                    <div className="col-span-1">
                      <label className="block text-xs font-medium text-slate-500 mb-1.5">카테고리</label>
                      <select
                        value={editForm.category}
                        onChange={(e) => updateEditForm({ category: e.target.value })}
                        disabled={!isEditMode}
                        className={`w-full px-3 py-2 border rounded-xl text-sm ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-50 border-slate-200 text-slate-700'}`}
                      >
                        <option value="">카테고리 선택</option>
                        {categoryOptions.map((category) => (
                          <option key={category} value={category}>{category}</option>
                        ))}
                      </select>
                    </div>
                    <div className="col-span-1">
                      <label className="block text-xs font-medium text-slate-500 mb-1.5">운영 상태</label>
                      <select
                        value={editForm.statusCode}
                        onChange={(e) => updateEditForm({ statusCode: e.target.value })}
                        disabled={!isEditMode}
                        className={`w-full px-3 py-2 border rounded-xl text-sm ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-50 border-slate-200 text-slate-700'}`}
                      >
                        <option value="draft">검수중</option>
                        <option value="active">운영중</option>
                        <option value="paused">일시중지</option>
                        <option value="ended">종료</option>
                      </select>
                    </div>
                    <div className="col-span-2">
                      <label className="block text-xs font-medium text-slate-500 mb-1.5">랜딩 URL</label>
                      <input
                        type="url"
                        value={editForm.landingUrl}
                        onChange={(e) => updateEditForm({ landingUrl: e.target.value })}
                        disabled={!isEditMode}
                        className={`w-full px-3 py-2 border rounded-xl text-sm ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-50 border-slate-200 text-slate-700'}`}
                        placeholder="https://onoffcpa.icrm.co.kr/merchant/..."
                      />
                      <p className="mt-1 text-[11px] text-slate-400">클릭 후 이동할 머천트 랜딩 경로 또는 URL입니다.</p>
                    </div>
                    <div className="col-span-2">
                      <label className="block text-xs font-medium text-slate-500 mb-1.5">
                        홍보 링크 독립 도메인
                        <span className="ml-2 font-normal text-slate-400">onoffcpa 전용 · 링크커넥트와 분리</span>
                      </label>
                      <input
                        type="url"
                        value={editForm.trackingBaseUrl}
                        onChange={(e) => updateEditForm({ trackingBaseUrl: e.target.value })}
                        disabled={!isEditMode}
                        className={`w-full px-3 py-2 border rounded-xl text-sm ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-50 border-slate-200 text-slate-700'}`}
                        placeholder="https://example.com"
                      />
                      <p className="mt-1 text-[11px] text-slate-400 leading-relaxed">
                        이 상품의 파트너 홍보 링크(/r/)·상담 랜딩(/c/)에 사용됩니다. 도메인만 입력하고 DNS를
                        이 onoffcpa 서버로 연결하세요. 비우면 메인 사이트 도메인을 씁니다.
                        air911 등 링크커넥트에 이미 연결된 도메인은 사용할 수 없으며, 링크커넥트 연결은 그대로 유지됩니다.
                      </p>
                      {editForm.trackingBaseUrl.trim() !== '' && (
                        <p className="mt-1 text-[11px] text-cyan-700 bg-cyan-50 border border-cyan-100 rounded-lg px-2.5 py-1.5">
                          {`홍보 링크 예시: ${editForm.trackingBaseUrl.replace(/\/$/, '')}/r/{코드}`}
                        </p>
                      )}
                    </div>
                  </div>
                </section>

                {/* Pricing / Margin */}
                <section>
                  <h4 className="text-sm font-bold text-slate-900 mb-4 pb-2 border-b border-slate-100 flex items-center justify-between">
                    단가 및 마진 설정
                    {!isEditMode && selectedCampaign && <span className="text-xs font-normal text-emerald-600 bg-emerald-50 px-2 py-1 rounded-md">DB당 단가: {selectedCampaign.partnerPrice.toLocaleString()}원</span>}
                  </h4>
                  
                  <div className="bg-slate-50 p-4 rounded-xl border border-slate-200 space-y-4">
                    <div className="grid grid-cols-2 gap-4">
                      <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1.5">광고주 차감 단가</label>
                        <div className="relative">
                          <input
                            type="number"
                            value={editForm.advertiserPrice || ''}
                            onChange={(e) => updateEditForm({ advertiserPrice: Number(e.target.value) })}
                            disabled={!isEditMode}
                            className={`w-full pl-3 pr-8 py-2.5 border rounded-xl text-sm font-bold text-slate-900 ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-100 border-slate-200'}`}
                          />
                          <span className="absolute right-3 top-1/2 -translate-y-1/2 text-sm text-slate-500">원</span>
                        </div>
                        <p className="text-[11px] text-slate-400 mt-1">광고비 잔액에서 차감될 금액</p>
                      </div>
                      
                      <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1.5">파트너 지급 단가</label>
                        <div className="relative">
                          <input
                            type="number"
                            value={editForm.partnerPrice || ''}
                            onChange={(e) => updateEditForm({ partnerPrice: Number(e.target.value) })}
                            disabled={!isEditMode}
                            className={`w-full pl-3 pr-8 py-2.5 border rounded-xl text-sm font-bold text-slate-900 ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-100 border-slate-200'}`}
                          />
                          <span className="absolute right-3 top-1/2 -translate-y-1/2 text-sm text-slate-500">원</span>
                        </div>
                        <p className="text-[11px] text-slate-400 mt-1">메인·CPA 목록에 표시되는 DB당 수익금 / 파트너 지급액</p>
                      </div>
                    </div>
                    
                    {isEditMode && (
                      <div className="pt-3 border-t border-slate-200 flex justify-between items-center bg-slate-900 -mx-4 -mb-4 p-4 rounded-b-xl text-white">
                        <span className="text-sm font-medium text-slate-400">DB당 마진</span>
                        <div className="text-xl font-bold text-emerald-400 flex items-center gap-1">
                          {Math.max(0, editForm.advertiserPrice - editForm.partnerPrice).toLocaleString()}
                          <span className="text-sm text-emerald-500/70 font-medium">원</span>
                        </div>
                      </div>
                    )}
                  </div>
                </section>

                {/* Criteria */}
                <section>
                  <h4 className="text-sm font-bold text-slate-900 mb-4 pb-2 border-b border-slate-100">기준 설정</h4>
                  <div className="space-y-4">
                    <div>
                      <label className="block text-xs font-medium text-slate-500 mb-1.5">승인 기준 (파트너 공개)</label>
                      <textarea 
                        disabled={!isEditMode}
                        className={`w-full px-3 py-2 border rounded-xl text-sm resize-none h-20 ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-50 border-slate-200 text-slate-700'}`}
                        defaultValue="본인 통화 완료 후 정상 접수건에 한해 승인됩니다."
                      />
                    </div>
                    <div>
                      <label className="block text-xs font-medium text-slate-500 mb-1.5">취소 기준 (파트너 공개)</label>
                      <textarea 
                        disabled={!isEditMode}
                        className={`w-full px-3 py-2 border rounded-xl text-sm resize-none h-20 ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-50 border-slate-200 text-slate-700'}`}
                        defaultValue="- 3회 이상 부재중, 결번, 장난전화\n- 중복 접수, 타인 명의 도용\n- 미성년자, 해외 거주자"
                      />
                    </div>
                    
                    <div className="grid grid-cols-2 gap-4">
                      <div>
                        <label className="block text-xs font-medium text-slate-500 mb-1.5">허용 채널</label>
                        <input
                          type="text"
                          value={editForm.allowedChannels}
                          onChange={(e) => updateEditForm({ allowedChannels: e.target.value })}
                          disabled={!isEditMode}
                          className={`w-full px-3 py-2 border rounded-xl text-sm ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-50 border-slate-200 text-slate-700'}`}
                        />
                      </div>
                      <div>
                        <label className="block text-xs font-medium text-slate-500 mb-1.5">금지 채널</label>
                        <input
                          type="text"
                          value={editForm.forbiddenChannels}
                          onChange={(e) => updateEditForm({ forbiddenChannels: e.target.value })}
                          disabled={!isEditMode}
                          className={`w-full px-3 py-2 border rounded-xl text-sm ${isEditMode ? 'bg-white border-slate-300 focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500' : 'bg-slate-50 border-slate-200 text-slate-700'}`}
                        />
                      </div>
                    </div>
                  </div>
                </section>

                <div className="bg-amber-50 border border-amber-200 p-4 rounded-xl">
                  <h5 className="text-amber-900 font-bold text-sm mb-2 flex items-center gap-1.5">
                    <AlertCircle size={16} /> 광고상품 운영 주의사항
                  </h5>
                  <ul className="text-amber-800 text-xs space-y-1.5 list-disc pl-4">
                    <li>단가 변경은 파트너 수익에 직접적인 영향을 주므로 신중하게 진행해주세요.</li>
                    <li>운영중인 상품을 일시중지/종료 시 파트너 홍보 링크 접속이 즉시 차단됩니다.</li>
                    <li>승인 및 취소 기준은 파트너센터에 공개되므로 명확하게 작성해주세요.</li>
                  </ul>
                </div>

              </div>
              
              {/* Actions Footer */}
              <div className="p-4 border-t border-slate-200 bg-white grid grid-cols-2 gap-2 z-20">
                {error && isEditMode ? (
                  <div className="col-span-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                    {error}
                  </div>
                ) : null}
                {successMessage && !isEditMode ? (
                  <div className="col-span-2 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-800">
                    {successMessage}
                  </div>
                ) : null}
                {isEditMode ? (
                  <>
                    <button
                      onClick={() => {
                        if (!editForm.id) {
                          setEditForm(null);
                          setSelectedCampaign(null);
                        }
                        setIsEditMode(false);
                      }}
                      className="py-2.5 bg-white border border-slate-200 text-slate-700 rounded-xl text-sm font-bold hover:bg-slate-100 transition-colors shadow-sm"
                    >
                      취소
                    </button>
                    <button
                      onClick={handleSave}
                      disabled={saving}
                      className="py-2.5 bg-slate-900 text-white rounded-xl text-sm font-bold hover:bg-slate-800 transition-colors shadow-sm disabled:opacity-50"
                    >
                      {saving ? '저장 중...' : '저장하기'}
                    </button>
                  </>
                ) : (
                  <>
                    <button className="col-span-2 py-2.5 bg-white border border-slate-200 text-slate-700 rounded-xl text-sm font-bold hover:bg-slate-100 transition-colors flex justify-center items-center gap-1.5 shadow-sm">
                      <Copy size={14} /> 상품 복사하기
                    </button>
                    <button className="py-2.5 bg-white border border-slate-200 text-slate-700 rounded-xl text-sm font-bold hover:bg-slate-100 transition-colors flex justify-center items-center gap-1.5 shadow-sm">
                      <Database size={14} /> 접수 디비보기
                    </button>
                    {selectedCampaign && selectedCampaign.statusCode === 'active' ? (
                      <button
                        onClick={() => handleStatusChange('pause')}
                        disabled={saving}
                        className="py-2.5 bg-orange-100 text-orange-700 rounded-xl text-sm font-bold hover:bg-orange-200 transition-colors shadow-sm flex justify-center items-center gap-1.5 disabled:opacity-50"
                      >
                        <PauseCircle size={14} /> 일시중지
                      </button>
                    ) : selectedCampaign ? (
                      <button
                        onClick={() => handleStatusChange('activate')}
                        disabled={saving}
                        className="py-2.5 bg-slate-900 text-white rounded-xl text-sm font-bold hover:bg-slate-800 transition-colors shadow-sm flex justify-center items-center gap-1.5 disabled:opacity-50"
                      >
                        <Activity size={14} /> 운영 시작
                      </button>
                    ) : null}
                  </>
                )}
              </div>
            </div>
          </div>
        )}
      </div>

      {guidePanel ? (
        <AdminCampaignPromoGuidePanel
          campaignId={guidePanel.id}
          campaignName={guidePanel.name}
          advertiserName={guidePanel.advertiser}
          onClose={() => setGuidePanel(null)}
          onUpdated={loadCampaigns}
        />
      ) : null}
    </AdminLayout>
  );
}

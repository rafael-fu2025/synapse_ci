import { bindApiClient, request, type ApiBinding } from '../client';

export interface GuidanceCallSlip {
  id: number;
  person_id: number;
  call_slip_number: string;
  call_date: string;
  call_time: string;
  purpose: string;
  purpose_other: string | null;
  attendance_status: 'pending' | 'acknowledged' | 'attended' | 'missed' | 'cancelled' | string;
  acknowledged_at: string | null;
  attended_at: string | null;
  issuing_counselor_user_id: number;
  counselor_name: string;
}

export interface StudentReferralSummary {
  id: number;
  referral_code: string;
  target_module: 'clinic' | 'guidance' | string;
  status: 'submitted' | 'acknowledged' | 'under_review' | 'converted_to_case' | 'declined' | 'closed' | string;
  created_at: string;
}

export interface GuidanceDashboardPayload {
  person_id: number;
  tenant_id: number;
  surface: string;
  call_slips: GuidanceCallSlip[];
  referrals?: StudentReferralSummary[];
}

export function dashboard(binding?: ApiBinding): Promise<{ data: GuidanceDashboardPayload }> {
  return (binding ? bindApiClient(binding).request : request)<{ data: GuidanceDashboardPayload }>('api/v1/guidance/dashboard');
}

export function acknowledgeCallSlip(id: number, binding?: ApiBinding): Promise<{ data: GuidanceCallSlip }> {
  return (binding ? bindApiClient(binding).request : request)<{ data: GuidanceCallSlip }>(
    `api/v1/guidance/call-slips/${id}/acknowledge`,
    { method: 'POST' },
  );
}

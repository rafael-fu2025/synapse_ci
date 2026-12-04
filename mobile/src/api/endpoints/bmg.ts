import { bindApiClient, request, type ApiBinding } from '../client';

export type BmgUnitStatus = 'active' | 'maintenance' | 'offline';
export type BmgCommandType = 'run_now' | 'stop';

export interface BmgUnit {
  id: number;
  unit_code: string;
  name: string;
  status: BmgUnitStatus | string;
  drum_capacity_kg: string;
  updated_at: string | null;
}

export interface BmgSchedule {
  version: number;
  enabled: boolean;
  timezone: string;
  times: string[];
  rotations: number;
  pwm: number | null;
  direction: string;
  next_run_at: string | null;
}

export interface BmgDevice {
  id: number;
  chip_mac: string;
  firmware_version: string | null;
  status: string;
  last_seen_at: string | null;
  seconds_since_seen: number | null;
  is_online: boolean;
  rtc_valid: boolean | null;
  applied_schedule_version: number | null;
}

export interface BmgBatch {
  id: number;
  unit_id: number;
  batch_code: string;
  status: string;
  total_input_weight_kg: string;
  total_output_weight_kg: string | null;
  notes: string | null;
  started_at: string | null;
  released_at: string | null;
}

export interface BmgCommand {
  id: number;
  command: BmgCommandType | string;
  rotations: number | null;
  status: string;
  error_message: string | null;
  created_at: string | null;
  expires_at: string | null;
  acknowledged_at: string | null;
}

export interface BmgRun {
  id: number;
  trigger_type: string;
  status: string;
  rotations_completed: number | null;
  occurred_at: string | null;
  error_message: string | null;
}

export interface BmgAccess {
  can_manage: boolean;
  can_cancel_batch: boolean;
  can_configure: boolean;
  can_hardware: boolean;
  hardware_enabled: boolean;
}

export interface BmgStats {
  total: number;
  active: number;
  maintenance: number;
  bound: number;
  online: number;
  active_batches: number;
}

export interface BmgUnitSummary {
  unit: BmgUnit;
  schedule: BmgSchedule;
  device: BmgDevice | null;
  active_batch: BmgBatch | null;
  hardware_enabled: boolean;
}

export interface BmgUnitsResponse {
  data: BmgUnitSummary[];
  meta: {
    stats: BmgStats;
    access: BmgAccess;
    server_time: string;
  };
}

export interface BmgUnitDetail {
  unit: BmgUnit;
  schedule: BmgSchedule;
  device: BmgDevice | null;
  hardware_enabled: boolean;
  active_batch: BmgBatch | null;
  past_batches: BmgBatch[];
  commands: BmgCommand[];
  runs: BmgRun[];
}

export interface BmgUnitDetailResponse {
  data: BmgUnitDetail;
  meta: {
    access: BmgAccess;
    server_time: string;
  };
}

export interface BmgCommandPayload {
  command: BmgCommandType;
  rotations?: number;
  expected_version: number;
}

export interface BmgSchedulePayload {
  enabled: boolean;
  times: string[];
  rotations: number;
  pwm: number | null;
  expected_version: number;
}

export interface BmgStartBatchPayload {
  input_weight_kg: string;
  notes?: string | null;
}

export interface BmgReleaseBatchPayload {
  output_weight_kg?: string | null;
  notes?: string | null;
}

export interface BmgCancelBatchPayload {
  reason: string;
}

export interface BmgActionResponse<T = unknown> {
  data: T;
  message: string;
}

export function listBmgUnits(binding?: ApiBinding): Promise<BmgUnitsResponse> {
  return (binding ? bindApiClient(binding).request : request)<BmgUnitsResponse>('/api/v1/bmg/units');
}

export function getBmgUnit(unitId: number, binding?: ApiBinding): Promise<BmgUnitDetailResponse> {
  return (binding ? bindApiClient(binding).request : request)<BmgUnitDetailResponse>(`/api/v1/bmg/units/${unitId}`);
}

export function sendBmgCommand(
  unitId: number,
  body: BmgCommandPayload,
  binding?: ApiBinding,
): Promise<BmgActionResponse<{ command_id: number; status: string }>> {
  return (binding ? bindApiClient(binding).request : request)(`/api/v1/bmg/units/${unitId}/command`, { method: 'POST', body });
}

export function saveBmgSchedule(
  unitId: number,
  body: BmgSchedulePayload,
  binding?: ApiBinding,
): Promise<BmgActionResponse<{ schedule: BmgSchedule }>> {
  return (binding ? bindApiClient(binding).request : request)(`/api/v1/bmg/units/${unitId}/schedule`, { method: 'POST', body });
}

export function startBmgBatch(
  unitId: number,
  body: BmgStartBatchPayload,
  binding?: ApiBinding,
): Promise<BmgActionResponse<BmgBatch>> {
  return (binding ? bindApiClient(binding).request : request)(`/api/v1/bmg/units/${unitId}/batches`, { method: 'POST', body });
}

export function releaseBmgBatch(
  batchId: number,
  body: BmgReleaseBatchPayload,
  binding?: ApiBinding,
): Promise<BmgActionResponse<BmgBatch>> {
  return (binding ? bindApiClient(binding).request : request)(`/api/v1/bmg/batches/${batchId}/release`, { method: 'POST', body });
}

export function cancelBmgBatch(
  batchId: number,
  body: BmgCancelBatchPayload,
  binding?: ApiBinding,
): Promise<BmgActionResponse<BmgBatch>> {
  return (binding ? bindApiClient(binding).request : request)(`/api/v1/bmg/batches/${batchId}/cancel`, { method: 'POST', body });
}

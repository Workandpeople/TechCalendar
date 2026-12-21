export type MobileUser = {
  id: number;
  first_name: string | null;
  last_name: string | null;
  full_name: string;
  initials: string;
  email: string;
  must_change_password: boolean;
  notification_mail_enabled: boolean;
  notification_push_enabled: boolean;
  phone: string | null;
  address: string | null;
  department_code: string | null;
  day_start_time: string | null;
  day_end_time: string | null;
};

export type PlanningAppointment = {
  id: number;
  external_source: string | null;
  external_reference: string | null;
  service_label: string;
  service_type: string | null;
  service_name: string | null;
  customer_name: string;
  customer_phone: string | null;
  address: string;
  postal_code: string | null;
  city: string | null;
  latitude: number | null;
  longitude: number | null;
  starts_at: string;
  ends_at: string;
  duration_minutes: number;
  comment: string | null;
  documents: PlanningAppointmentDocument[];
  status_label?: string;
  details_path?: string | null;
  report_path?: string;
  can_upload_document?: boolean;
  can_report?: boolean;
};

export type AppointmentDetails = {
  next_document_path?: string | null;
  documents: PlanningAppointmentDocument[];
  can_upload_document?: boolean;
  can_report?: boolean;
  snapshot?: string | null;
  report_context?: string;
  context_signature?: string;
};

export type PlanningAppointmentDocument = {
  id: number | string | null;
  outcome?: 'satisfactory' | 'unsatisfactory' | 'unverifiable' | null;
  scope: string | null;
  name: string;
  comment: string | null;
  url: string | null;
  is_private: boolean;
  is_delegataire: boolean;
};

export type PlanningWidgets = {
  today_count: number;
  week_count: number;
  week_planned_hours: number;
  week_drive_km: number;
  week_drive_hours: number;
  week_overtime_hours: number;
  next_appointment: PlanningAppointment | null;
};

export type PlanningPayload = {
  demo?: boolean;
  mar_state?: string;
  generated_at: string;
  period: {
    start: string;
    end: string;
  };
  widgets: PlanningWidgets;
  appointments: PlanningAppointment[];
};

export type PlanningCacheInfo = {
  cached_at: string;
  generated_at: string | null;
};

export type LoginPayload = {
  token: string;
  token_type: 'Bearer';
  expires_at: string | null;
  user: MobileUser;
};

export type ChangePasswordPayload = {
  message: string;
  user: MobileUser;
};

export type ForgotPasswordPayload = {
  message: string;
};

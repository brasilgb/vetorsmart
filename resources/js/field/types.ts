export type CheckType = 'check_in' | 'check_out';
export type Outcome = 'completed' | 'not_performed' | 'pending';

export type ServerCheck = {
    at: string;
    outcome: Outcome | null;
    conflict: string | null;
};

export type FieldAppointment = {
    id: number;
    date: string;
    time: string;
    ends: string;
    title: string;
    is_visit: boolean;
    status: 'scheduled' | 'completed' | 'not_performed' | 'cancelled';
    status_label: string;
    awaiting_team: boolean;
    description: string | null;
    customer: string | null;
    phone: string | null;
    whatsapp_url: string | null;
    address: string | null;
    route_url: string | null;
    check_in: ServerCheck | null;
    check_out: ServerCheck | null;
};

/** Answer of /campo/dados, kept on the phone. */
export type FieldDay = {
    csrf_token: string;
    /** Company and user: what was recorded by one person is never sent as another. */
    owner_key: string;
    user: string;
    company: string;
    panel: boolean;
    professional: { id: number; name: string } | null;
    today: string;
    synced_at: string;
    appointments: FieldAppointment[];
};

/** A check-in or check-out made on the phone and not yet confirmed by the server. */
export type QueuedCheck = {
    uuid: string;
    owner_key: string;
    appointment_id: number;
    customer: string | null;
    type: CheckType;
    outcome: Outcome | null;
    note: string | null;
    occurred_at: string;
    latitude: number | null;
    longitude: number | null;
    accuracy_meters: number | null;
    /** Wait for the location until this instant (epoch ms) before sending. */
    hold_until: number;
    /** The server refused it: it stays visible until the person decides. */
    error: string | null;
};

import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api } from './api';
import { activeProvisioningRows, buildEmployeeProvisioningPayload, changeProvisioningDepartment, changeProvisioningOffice, employeeEmploymentTypeOptions, provisioningDesignations, provisioningTeams } from './employeeProvisioning';
import {
  apiBlob, buildEmploymentClassification, loadCandidate, loadReviewDetails, loadReviewQueue, openDocument, policyContentPath,
  provisionEmployee, reviewOnboarding, saveJson, uploadDocument,
  type DocumentItem, type Orientation, type PolicyItem,
} from './onboarding';

type Props = { role: string; employeeId: number | null };
type RecordValue = Record<string, string>;

const sections = ['Personal details', 'Addresses & contacts', 'Education', 'Work history', 'Documents', 'Policies', 'Orientation', 'Review & submit'];
const emptyAddress = () => ({ line_1: '', line_2: '', locality: '', city: '', district: '', state: '', postal_code: '', country_code: 'IN', proof_document_id: '' });
function initialAddresses(snapshot: Awaited<ReturnType<typeof loadCandidate>>) {
  const addressRecord = (raw: unknown) => {
    const row = raw && typeof raw === 'object' ? raw as Record<string, unknown> : {};
    return Object.fromEntries(Object.keys(emptyAddress()).map((key) => [key, String(row[key] ?? (key === 'country_code' ? 'IN' : ''))])) as ReturnType<typeof emptyAddress>;
  };
  const current = addressRecord(snapshot.addresses.current_address); const permanent = addressRecord(snapshot.addresses.permanent_address);
  const same = Boolean(snapshot.addresses.same_as_current_address) || (Boolean(snapshot.addresses.current_address) && Boolean(snapshot.addresses.permanent_address)
    && Object.keys(emptyAddress()).filter((key) => key !== 'proof_document_id').every((key) => current[key as keyof ReturnType<typeof emptyAddress>] === permanent[key as keyof ReturnType<typeof emptyAddress>]));
  return { same_as_current_address: same, current_address: current, permanent_address: permanent };
}

function Panel({ title, children }: { title: string; children: ReactNode }) {
  return <section className="glass-card onboarding-card"><h2>{title}</h2>{children}</section>;
}

function Field({ label, value, onChange, type = 'text', required = false, maxLength, max, error }: {
  label: string; value: string; onChange: (value: string) => void; type?: string; required?: boolean; maxLength?: number; max?: string; error?: string;
}) {
  const id = `onboarding-${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;
  return <label className="onboarding-field" htmlFor={id}>{label}
    <input id={id} type={type} value={value} onChange={(event) => onChange(event.target.value)} required={required} maxLength={maxLength} max={max} />
    {error && <span role="alert" className="field-error">{error}</span>}
  </label>;
}

function SelectField({ label, value, onChange, options, required = false, error }: {
  label: string; value: string; onChange: (value: string) => void; options: Array<[string, string]>; required?: boolean; error?: string;
}) {
  const id = `onboarding-${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;
  return <label className="onboarding-field" htmlFor={id}>{label}<select id={id} value={value} onChange={(event) => onChange(event.target.value)} required={required}>
    <option value="">Choose…</option>{options.map(([key, name]) => <option key={key} value={key}>{name}</option>)}
  </select>{error && <span role="alert" className="field-error">{error}</span>}</label>;
}

function errorText(error: unknown): string {
  if (error instanceof ApiError) return error.status === 401 ? 'Your secure session expired. Sign in again.'
    : error.status === 403 ? 'This action is not permitted for the current account or workspace.'
      : error.status === 503 ? error.message : error.message;
  return 'The request could not be completed. Check your connection and retry.';
}

function CandidateOnboarding({ employeeId }: { employeeId: number }) {
  const query = useQuery({ queryKey: ['candidate-onboarding', employeeId], queryFn: () => loadCandidate(employeeId), staleTime: 0 });
  if (query.isPending) return <Panel title="Candidate onboarding"><p role="status">Loading your securely saved onboarding…</p></Panel>;
  if (query.isError || !query.data) return <Panel title="Candidate onboarding"><p role="alert">{errorText(query.error)}</p><button className="primary-button" onClick={() => void query.refetch()}>Retry</button></Panel>;
  return <CandidateForm employeeId={employeeId} snapshot={query.data} />;
}

function CandidateForm({ employeeId, snapshot }: { employeeId: number; snapshot: Awaited<ReturnType<typeof loadCandidate>> }) {
  const client = useQueryClient();
  const [section, setSection] = useState(0); const [busy, setBusy] = useState(false); const [error, setError] = useState(''); const [notice, setNotice] = useState('');
  const [personalDraft, setPersonalDraft] = useState<RecordValue | null>(null);
  const personal = personalDraft ?? Object.fromEntries(['full_name', 'father_name', 'mother_name', 'date_of_birth', 'gender', 'personal_email', 'mobile_number', 'alternate_number'].map((key) => [key, String(snapshot.personal[key] ?? '')]));
  const setPersonal = (value: RecordValue) => setPersonalDraft(value);
  const [addressesDraft, setAddressesDraft] = useState<ReturnType<typeof initialAddresses> | null>(null);
  const addresses = addressesDraft ?? initialAddresses(snapshot);
  const setAddresses = (value: ReturnType<typeof initialAddresses>) => setAddressesDraft(value);
  const [classificationDraft, setClassificationDraft] = useState<RecordValue | null>(null);
  const classification = classificationDraft ?? Object.fromEntries(['employment_category', 'declared_experience_years', 'declared_experience_months', 'previous_employer_count'].map((key) => [key, String(snapshot.classification[key] ?? '')]));
  const setClassification = (value: RecordValue) => setClassificationDraft(value);
  /* no client-side persistence; server refresh remains the recovery source */
  const [education, setEducation] = useState<RecordValue>({ qualification: '', course: '', institution: '', board_or_university: '', passing_year: '', score_type: '', score_value: '', score_max: '', specialization: '', qualification_status: 'completed', certificate_document_id: '', marksheet_document_id: '' });
  const [editingEducationId, setEditingEducationId] = useState<number | null>(null);
  const [employer, setEmployer] = useState<RecordValue>({ company_name: '', company_address: '', joined_on: '', left_on: '', designation: '', department: '', reporting_manager_name: '', reporting_manager_email: '', reporting_manager_phone: '', experience_kind: 'professional' });
  const [latestEmployerId, setLatestEmployerId] = useState('');
  const [documentType, setDocumentType] = useState(''); const [employmentHistoryId, setEmploymentHistoryId] = useState(''); const [evidencePeriod, setEvidencePeriod] = useState('');
  const [contact, setContact] = useState<RecordValue>({ contact_name: '', relationship: '', phone_number: '', alternate_phone_number: '', is_primary: 'false' });
  const [policyRead, setPolicyRead] = useState<number | null>(null);
  const [policyVideo, setPolicyVideo] = useState<{ id: number; src: string } | null>(null);
  const [videoUrl, setVideoUrl] = useState<string | null>(null);
  const [videoError, setVideoError] = useState('');
  const videoRef = useRef<HTMLVideoElement>(null);
  const progressRef = useRef<{ sessionId: string | null; sequence: number; lastSent: number; sending: boolean }>(
    { sessionId: snapshot.orientation.playback_session_id ?? null, sequence: snapshot.orientation.next_event_sequence ?? 1,
      lastSent: snapshot.orientation.position_seconds ?? 0, sending: false },
  );

  useEffect(() => {
    progressRef.current = { sessionId: snapshot.orientation.playback_session_id ?? null,
      sequence: snapshot.orientation.next_event_sequence ?? 1, lastSent: snapshot.orientation.position_seconds ?? 0, sending: false };
  }, [snapshot.orientation]);

  async function perform(label: string, action: () => Promise<unknown>, refresh = true, onSaved?: () => void) {
    setBusy(true); setError(''); setNotice('');
    try {
      await action();
      onSaved?.();
      if (refresh) await client.invalidateQueries({ queryKey: ['candidate-onboarding', employeeId] });
      setNotice(label);
    } catch (failure) { setError(errorText(failure)); }
    finally { setBusy(false); }
  }

  function field(setter: (value: RecordValue) => void, state: RecordValue, key: string) {
    return (value: string) => setter({ ...state, [key]: value });
  }

  async function openPolicy(policy: PolicyItem) {
    const path = policyContentPath(policy.content_url);
    if (!path) { setError('The server returned an untrusted policy content address.'); return; }
    if (policy.media_type === 'mp4') {
      await perform('Private policy video loaded. Watch it through to the end before marking it reviewed.', async () => {
        setPolicyVideo({ id: policy.id, src: path }); setPolicyRead(null);
      }, false);
      return;
    }
    const popup = window.open('about:blank', '_blank');
    if (popup) { popup.opener = null; popup.document.body.textContent = 'Loading the approved private policy…'; }
    await perform('Policy content opened. Review it, then choose “Mark read”.', async () => {
      const blob = await apiBlob(path); const url = URL.createObjectURL(blob);
      if (popup) popup.location.replace(url);
      setPolicyRead(policy.id);
    }, false);
  }

  async function markPolicyRead(policy: PolicyItem) {
    const acknowledgement = policy.media_type === 'mp4' ? { video_completed: true } : { scroll_acknowledged: true };
    await perform('Policy viewing acknowledgement saved for this login session.',
      () => saveJson(`/api/v1/onboarding/policies/${policy.id}/read`, 'POST', acknowledgement), true, () => {
        setPolicyRead(null); setPolicyVideo(null);
      });
  }

  async function deliverVideoProgress(position: number, force = false) {
    const state = progressRef.current;
    if (!state || state.sending || (!force && position - state.lastSent < 8)) return;
    if (state.sequence === 1 && state.sessionId === null && position !== 0) position = 0;
    state.sending = true;
    const eventId = crypto.randomUUID();
    try {
      const result = await saveJson<{ data: { session_id: string; next_event_sequence: number; position_seconds: number } }>(
        '/api/v1/onboarding/orientation/progress', 'POST', {
          position_seconds: Math.floor(position), session_id: state.sessionId, event_id: eventId, sequence: state.sequence,
        },
      );
      const saved = result.data;
      state.sessionId = saved.session_id; state.sequence = saved.next_event_sequence;
      state.lastSent = saved.position_seconds;
      setVideoError('');
      await client.invalidateQueries({ queryKey: ['candidate-onboarding', employeeId] });
    } catch (failure) { setVideoError(errorText(failure)); }
    finally { state.sending = false; }
  }

  async function loadOrientationVideo(orientation: Orientation) {
    setVideoError('');
    if (!orientation.configured || orientation.player_provider !== 'private_file') {
      setVideoError(orientation.configured ? 'This approved orientation uses an external player that is not integrated with the secure progress tracker.' : 'Orientation media has not been configured by HR. You cannot mark this step complete.');
      return;
    }
    await perform('Secure orientation video loaded.', async () => {
      const blob = await apiBlob('/api/v1/onboarding/orientation/content');
      setVideoUrl(URL.createObjectURL(blob));
    }, false);
  }

  useEffect(() => () => { if (videoUrl) URL.revokeObjectURL(videoUrl); }, [videoUrl]);

  const submitted = ['hr_review', 'approved'].includes(snapshot.status.stage);
  const updateField = (key: string, value: string) => setPersonal({ ...personal, [key]: value });
  const documentOptions = snapshot.documents.data;
  const upload = async (type: string, file: File | undefined, options: { employment_history_id?: number; employment_evidence_period?: string } = {}) => {
    if (!file) return;
    await perform(`${type.replaceAll('_', ' ')} upload saved.`, async () => { await uploadDocument(employeeId, type, file, options); });
  };
  const sectionBody = (() => {
    if (section === 0) return <Panel title="Personal information and profile photo"><form className="onboarding-form" onSubmit={(event: FormEvent) => { event.preventDefault(); void perform('Personal details saved as a server-side draft.', () => saveJson('/api/v1/onboarding/personal-information', 'PATCH', personal), true, () => setPersonalDraft(null)); }}>
      <Field label="Full name" value={personal.full_name ?? ''} onChange={updateField.bind(null, 'full_name')} required maxLength={160} />
      <Field label="Father / guardian name" value={personal.father_name ?? ''} onChange={updateField.bind(null, 'father_name')} />
      <Field label="Mother / guardian name" value={personal.mother_name ?? ''} onChange={updateField.bind(null, 'mother_name')} />
      <Field label="Date of birth" type="date" value={personal.date_of_birth ?? ''} onChange={updateField.bind(null, 'date_of_birth')} required />
      <SelectField label="Gender" value={personal.gender ?? ''} onChange={updateField.bind(null, 'gender')} required options={[
        ['male', 'Male'], ['female', 'Female'], ['other', 'Other'], ['prefer_not_to_say', 'Prefer not to say'],
      ]} />
      <Field label="Personal email" type="email" value={personal.personal_email ?? ''} onChange={updateField.bind(null, 'personal_email')} />
      <Field label="Mobile number" value={personal.mobile_number ?? ''} onChange={updateField.bind(null, 'mobile_number')} required />
      <Field label="Alternate number" value={personal.alternate_number ?? ''} onChange={updateField.bind(null, 'alternate_number')} />
      <button className="primary-button" disabled={busy || submitted}>{busy ? 'Saving…' : 'Save personal details'}</button>
    </form><div className="onboarding-divider"><strong>Profile photograph</strong><p>Upload a current passport-size photograph. The server scans and privately stores the file.</p>
      <input aria-label="Upload profile photograph" type="file" accept="image/jpeg,image/png,image/webp" disabled={busy || submitted}
        onChange={(event) => void upload('passport_photo', event.target.files?.[0])} />
      {personal.photo_document_id && <p className="status">Current photo evidence ID {String(personal.photo_document_id)}.</p>}
    </div></Panel>;

    if (section === 1) return <><Panel title="Current and permanent address"><p className="status">Addresses save as a server-side draft. Use the official country code, such as IN.</p>
      <label className="onboarding-checkbox"><input type="checkbox" checked={addresses.same_as_current_address} onChange={(event) => setAddresses({ ...addresses, same_as_current_address: event.target.checked })} /> Permanent address is the same as current address</label>
      {(['current_address', ...(addresses.same_as_current_address ? [] : ['permanent_address'])] as Array<'current_address' | 'permanent_address'>).map((kind) => <fieldset key={kind} className="onboarding-fieldset"><legend>{kind === 'current_address' ? 'Current address' : 'Permanent address'}</legend>
        {Object.entries({ line_1: 'Address line 1', line_2: 'Address line 2', locality: 'Locality', city: 'City', district: 'District', state: 'State', postal_code: 'Postal code', country_code: 'Country code' }).map(([key, label]) => <Field key={`${kind}-${key}`} label={label} value={addresses[kind][key as keyof ReturnType<typeof emptyAddress>]} onChange={(value) => setAddresses({ ...addresses, [kind]: { ...addresses[kind], [key]: value } })} required={['line_1', 'city', 'state', 'postal_code', 'country_code'].includes(key)} />)}
        <SelectField label={`${kind} proof document`} value={addresses[kind].proof_document_id} onChange={(value) => setAddresses({ ...addresses, [kind]: { ...addresses[kind], proof_document_id: value } })}
          options={documentOptions.filter((document) => document.document_type === 'address_proof' && ['pending', 'verified'].includes(document.verification_status)).map((document) => [String(document.id), `Evidence ${document.id} (${document.verification_status})`])} />
        <input aria-label={`Upload ${kind} proof`} type="file" accept="application/pdf,image/jpeg,image/png" disabled={busy || submitted}
          onChange={(event) => void upload('address_proof', event.target.files?.[0])} />
      </fieldset>)}
      <button className="primary-button" disabled={busy || submitted} onClick={() => void perform('Addresses saved as a server-side draft.', () => saveJson('/api/v1/onboarding/addresses-and-contacts', 'PATCH', addresses), true, () => setAddressesDraft(null))}>{busy ? 'Saving…' : 'Save addresses'}</button>
    </Panel><Panel title="Emergency contacts"><p className="status">Current contacts: {snapshot.emergencyContacts.data.length}. New contacts are recorded under your own employee identity.</p>
      <form className="onboarding-form" onSubmit={(event) => { event.preventDefault(); void perform('Emergency contact saved.', () => saveJson(`/api/v1/employees/${employeeId}/emergency-contacts`, 'POST', {
        contact_name: contact.contact_name, relationship: contact.relationship, phone_number: contact.phone_number,
        alternate_phone_number: contact.alternate_phone_number || null, is_primary: contact.is_primary === 'true',
      })).then(() => setContact({ contact_name: '', relationship: '', phone_number: '', alternate_phone_number: '', is_primary: 'false' })); }}>
        {snapshot.emergencyContacts.data.map((item, index) => <div className="onboarding-record" key={String(item.id ?? index)}><strong>{String(item.contact_name ?? 'Contact')}</strong><span>{String(item.relationship ?? '')} · {String(item.phone_number ?? '')}</span></div>)}
        <Field label="Contact name" value={contact.contact_name} onChange={field(setContact, contact, 'contact_name')} required />
        <Field label="Relationship" value={contact.relationship} onChange={field(setContact, contact, 'relationship')} required />
        <Field label="Phone number" value={contact.phone_number} onChange={field(setContact, contact, 'phone_number')} required />
        <Field label="Alternate phone" value={contact.alternate_phone_number} onChange={field(setContact, contact, 'alternate_phone_number')} />
        <SelectField label="Primary contact" value={contact.is_primary} onChange={field(setContact, contact, 'is_primary')} options={[["true", "Yes"], ["false", "No"]]} />
        <button className="primary-button" disabled={busy || submitted}>Save emergency contact</button>
      </form>
    </Panel></>;

    if (section === 2) return <Panel title="Educational qualifications"><p className="status">Add each qualification and attach its required certificate or marksheet. Records persist on the server and can be resumed after signing in again.</p>
      {snapshot.education.data.map((record, index) => <div className="onboarding-record" key={String(record.id ?? index)}><strong>{String(record.qualification ?? 'Qualification')} · {String(record.institution ?? '')}</strong>
        <span>{String(record.qualification_status ?? '')} · {String(record.verification_status ?? 'pending')}</span>
        <button type="button" className="text-button" onClick={() => { setEducation(Object.fromEntries(Object.keys(education).map((key) => [key, String(record[key] ?? '')]))); setEditingEducationId(Number(record.id)); }}>Edit this record</button>
        <button type="button" className="text-button" disabled={busy} onClick={() => void perform('Education evidence validation refreshed.', () => saveJson(`/api/v1/onboarding/education-records/${record.id}/validate`, 'POST', {}))}>Validate evidence</button>
      </div>)}
      <form className="onboarding-form" onSubmit={(event) => { event.preventDefault(); const payload = Object.fromEntries(Object.entries(education).filter(([, value]) => value !== '').map(([key, value]) => [key, ['passing_year', 'certificate_document_id', 'marksheet_document_id'].includes(key) ? Number(value) : value]));
        void perform('Education record saved.', async () => { await saveJson(`/api/v1/onboarding/education-records${editingEducationId ? `/${editingEducationId}` : ''}`, editingEducationId ? 'PATCH' : 'POST', payload); setEditingEducationId(null); }); }}>
        <Field label="Qualification" value={education.qualification} onChange={field(setEducation, education, 'qualification')} required />
        <Field label="Course" value={education.course} onChange={field(setEducation, education, 'course')} />
        <Field label="Institution" value={education.institution} onChange={field(setEducation, education, 'institution')} required />
        <Field label="Board / university" value={education.board_or_university} onChange={field(setEducation, education, 'board_or_university')} />
        <Field label="Passing year" type="number" value={education.passing_year} onChange={field(setEducation, education, 'passing_year')} />
        <SelectField label="Qualification status" value={education.qualification_status} onChange={field(setEducation, education, 'qualification_status')} options={[["completed", "Completed"], ["pursuing", "Pursuing"], ["discontinued", "Discontinued"]]} required />
        <SelectField label="Score type" value={education.score_type} onChange={field(setEducation, education, 'score_type')} options={[["percentage", "Percentage"], ["cgpa", "CGPA"]]} />
        <Field label="Score" value={education.score_value} onChange={field(setEducation, education, 'score_value')} />
        <Field label="Maximum score" value={education.score_max} onChange={field(setEducation, education, 'score_max')} />
        <Field label="Specialization" value={education.specialization} onChange={field(setEducation, education, 'specialization')} />
        <SelectField label="Certificate document ID" value={education.certificate_document_id} onChange={field(setEducation, education, 'certificate_document_id')} options={documentOptions.filter((doc) => doc.document_type === 'education_certificate').map((doc) => [String(doc.id), `Document ${doc.id} (${doc.verification_status})`])} />
        <input aria-label="Upload education certificate" type="file" accept="application/pdf,image/jpeg,image/png" disabled={busy || submitted} onChange={(event) => void upload('education_certificate', event.target.files?.[0])} />
        <Field label="Marksheet document ID" value={education.marksheet_document_id} onChange={field(setEducation, education, 'marksheet_document_id')} />
        <input aria-label="Upload education marksheet" type="file" accept="application/pdf,image/jpeg,image/png" disabled={busy || submitted} onChange={(event) => void upload('education_marksheet', event.target.files?.[0])} />
        <button className="primary-button" disabled={busy || submitted}>{busy ? 'Saving…' : editingEducationId ? 'Update qualification' : 'Add qualification'}</button>
        {editingEducationId && <button type="button" className="text-button" onClick={() => setEditingEducationId(null)}>Cancel edit</button>}
      </form>
    </Panel>;

    if (section === 3) return <><Panel title="Employment classification"><p>Choose fresher or experienced. Experienced candidates must provide the declared experience and a complete prior-employer history.</p>
      <div className="onboarding-form"><SelectField label="Employment category" value={classification.employment_category ?? ''} onChange={(value) => setClassification({ employment_category: value, declared_experience_years: '', declared_experience_months: '', previous_employer_count: '' })} required options={[["fresher", "Fresher"], ["experienced", "Experienced"]]} />
        {classification.employment_category === 'experienced' && <>
          <Field label="Experience years" type="number" value={classification.declared_experience_years ?? ''} onChange={field(setClassification, classification, 'declared_experience_years')} required />
          <Field label="Experience months" type="number" value={classification.declared_experience_months ?? ''} onChange={field(setClassification, classification, 'declared_experience_months')} required />
          <Field label="Previous employer count" type="number" value={classification.previous_employer_count ?? ''} onChange={field(setClassification, classification, 'previous_employer_count')} required />
        </>}
        <button className="primary-button" disabled={busy || submitted} onClick={() => void perform('Employment classification saved.', () => saveJson('/api/v1/onboarding/employment-classification', 'PATCH', buildEmploymentClassification(classification)), true, () => setClassificationDraft(null))}>Save classification</button>
      </div>
    </Panel>{classification.employment_category === 'experienced' && <Panel title="Previous employment details"><p>Salary details are optional disclosures and remain protected under backend authorization. Only provide values requested by HR.</p>
      {Array.isArray(snapshot.employment.records) && (snapshot.employment.records as Array<Record<string, unknown>>).map((record) => <div key={String(record.id)} className="onboarding-record"><strong>{String(record.company_name)}</strong><span>{String(record.joined_on)} – {String(record.left_on ?? 'Current')}</span>
        <button type="button" className="text-button" onClick={() => setEmployer({ ...Object.fromEntries(Object.keys(employer).map((key) => [key, String(record[key] ?? '')])), id: String(record.id) })}>Edit employment record</button>
        <button type="button" className="text-button" onClick={() => void perform('Employment record removed.', () => saveJson(`/api/v1/onboarding/employment-history/${record.id}`, 'DELETE'))}>Remove record</button>
      </div>)}
      <form className="onboarding-form" onSubmit={(event) => { event.preventDefault(); void perform('Employment record saved.', () => saveJson(`/api/v1/onboarding/employment-history${employer.id ? `/${employer.id}` : ''}`, employer.id ? 'PATCH' : 'POST', Object.fromEntries(Object.entries(employer).filter(([key, value]) => key !== 'id' && value !== '')))); }}>
        <Field label="Previous employer" value={employer.company_name} onChange={field(setEmployer, employer, 'company_name')} required />
        <Field label="Company address" value={employer.company_address} onChange={field(setEmployer, employer, 'company_address')} />
        <Field label="Joined on" type="date" value={employer.joined_on} onChange={field(setEmployer, employer, 'joined_on')} required />
        <Field label="Last working date" type="date" value={employer.left_on} onChange={field(setEmployer, employer, 'left_on')} />
        <Field label="Designation" value={employer.designation} onChange={field(setEmployer, employer, 'designation')} />
        <Field label="Department" value={employer.department} onChange={field(setEmployer, employer, 'department')} />
        <Field label="Reporting manager" value={employer.reporting_manager_name} onChange={field(setEmployer, employer, 'reporting_manager_name')} />
        <Field label="Manager email" type="email" value={employer.reporting_manager_email} onChange={field(setEmployer, employer, 'reporting_manager_email')} />
        <Field label="Manager phone" value={employer.reporting_manager_phone} onChange={field(setEmployer, employer, 'reporting_manager_phone')} />
        <SelectField label="Experience type" value={employer.experience_kind} onChange={field(setEmployer, employer, 'experience_kind')} options={[["professional", "Professional"], ["internship", "Internship"]]} />
        <button className="primary-button" disabled={busy || submitted}>Save employer</button>
      </form>
      {Boolean(snapshot.employment.experience) && typeof snapshot.employment.experience === 'object' && <div className="onboarding-divider"><strong>Validated experience status</strong>
        <p>{String((snapshot.employment.experience as Record<string, unknown>).is_complete ? 'Timeline validated' : 'Complete all dates and resolve overlaps before confirming.')}</p>
        {Array.isArray((snapshot.employment.experience as Record<string, unknown>).latest_employer_candidates) && <SelectField label="Latest employer, based on last working date" value={latestEmployerId} onChange={setLatestEmployerId}
          options={((snapshot.employment.experience as Record<string, unknown>).latest_employer_candidates as number[]).map((id) => {
            const row = (snapshot.employment.records as Array<Record<string, unknown>>).find((record) => Number(record.id) === id);
            return [String(id), `${String(row?.company_name ?? `Employer ${id}`)} · ${String(row?.left_on ?? 'current')}`];
          })} />}
        <button className="primary-button" disabled={busy || submitted || !latestEmployerId || !(snapshot.employment.experience as Record<string, unknown>).snapshot_hash}
          onClick={() => void perform('Latest employer confirmation saved.', () => saveJson('/api/v1/onboarding/employment-history/latest-employer', 'PUT', {
            record_id: Number(latestEmployerId), snapshot_hash: (snapshot.employment.experience as Record<string, unknown>).snapshot_hash,
          }))}>Confirm selected latest employer</button></div>}
    </Panel>}</>;

    if (section === 4) return <Panel title="Required documents"><p>Files are sent directly to private backend storage; browser storage is not used. Uploads may fail closed while malware scanning is unavailable.</p>
      <div className="onboarding-record"><strong>Uploaded evidence</strong>{documentOptions.length === 0 ? <p>No documents uploaded yet.</p> : documentOptions.map((doc: DocumentItem) => <div className="document-row" key={doc.id}>
        <span>{doc.document_type.replaceAll('_', ' ')} · {doc.verification_status}</span>
        <button type="button" className="text-button" disabled={busy} onClick={() => void perform('Protected document opened.', async () => {
          const blob = await openDocument(employeeId, doc.id); const url = URL.createObjectURL(blob); const link = document.createElement('a'); link.href = url; link.target = '_blank'; link.rel = 'noopener'; link.click(); window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
        }, false)}>Open document</button>
      </div>)}</div>
      <p>Upload any document specifically requested by HR. Supported categories are enforced by the server.</p>
      <SelectField label="Document category" value={documentType} onChange={setDocumentType} options={[
        'identity', 'pan_card', 'masked_aadhaar', 'passport_identity', 'voter_identity', 'driving_licence', 'address_proof', 'education_certificate', 'education_marksheet', 'bank_account_proof',
        'employment_proof', 'employment_experience_certificate', 'employment_service_certificate', 'employment_relieving_letter', 'employment_combined_letter', 'employment_alternative_proof',
        'employment_salary_slip', 'employment_letter_of_recommendation', 'employment_professional_reference', 'employment_previous_offer', 'employment_appointment_letter',
        'employment_contract_excerpt', 'employment_salary_revision', 'employment_promotion_letter', 'employment_resignation_acceptance', 'employment_full_and_final',
        'employment_clearance_certificate', 'employment_salary_certificate', 'employment_salary_tds_declaration', 'employment_annual_salary_tds_certificate',
      ].map((type) => [type, type.replaceAll('_', ' ')])} />
      {documentType.startsWith('employment_') && <>
        <SelectField label="Previous employer" value={employmentHistoryId} onChange={setEmploymentHistoryId} required options={Array.isArray(snapshot.employment.records) ? (snapshot.employment.records as Array<Record<string, unknown>>).map((record) => [String(record.id), String(record.company_name)]) : []} />
        {documentType === 'employment_salary_slip' && <Field label="Salary slip period (first day of month)" type="date" value={evidencePeriod} onChange={setEvidencePeriod} required />}
      </>}
      <label className="onboarding-field">Upload selected document<input type="file" accept="application/pdf,image/jpeg,image/png,image/webp" disabled={busy || submitted} onChange={(event) => {
        if (!documentType) { setError('Choose the document category before selecting a file.'); return; }
        if (documentType.startsWith('employment_') && !employmentHistoryId) { setError('Select the matching previous employer for this document.'); return; }
        void upload(documentType, event.target.files?.[0], documentType.startsWith('employment_') ? { employment_history_id: Number(employmentHistoryId), employment_evidence_period: evidencePeriod || undefined } : {});
      }} /></label>
    </Panel>;

    if (section === 5) return <Panel title="Policies and acknowledgements"><p>Open or watch the current private version first. Videos must finish before you can mark them reviewed; then accept that exact published version.</p>
      {snapshot.policies.length === 0 && <p className="status">No current published policies were returned. Onboarding cannot bypass any server-required policy.</p>}
      {snapshot.policies.map((policy) => <div className="onboarding-record" key={policy.id}><strong>{policy.title || policy.policy_type.replaceAll('_', ' ')}</strong>
        <span>Version {policy.version} · {policy.media_type.toUpperCase()} · {policy.mandatory ? 'Required' : 'Optional'} · {policy.accepted ? 'Accepted' : policy.read_completed ? 'Viewed' : 'Not reviewed'}</span>
        <div className="onboarding-actions"><button type="button" className="secondary-button" disabled={busy} onClick={() => void openPolicy(policy)}>{policy.media_type === 'mp4' ? 'Load private video' : 'Open private policy'}</button>
          <button type="button" className="secondary-button" disabled={busy || !policyRead || policyRead !== policy.id} onClick={() => void markPolicyRead(policy)}>{policy.media_type === 'mp4' ? 'Mark video viewed' : 'Mark as read'}</button>
          <button type="button" className="primary-button" disabled={busy || !policy.read_completed || policy.accepted} onClick={() => void perform(`Policy ${policy.version} acceptance saved.`, () => saveJson(`/api/v1/onboarding/policies/${policy.id}/accept`, 'POST', { scroll_acknowledged: true }))}>Accept version {policy.version}</button>
        </div>{policyVideo?.id === policy.id && <video className="orientation-video" src={policyVideo.src} controls playsInline preload="metadata" aria-label={`${policy.title ?? 'Company policy'} video`}
          onEnded={() => setPolicyRead(policy.id)} />}</div>)}
    </Panel>;

    if (section === 6) return <Panel title="Required orientation"><p>The backend verifies content version, event order, playback session and server-timed progress. Seeking ahead or offline progress is not accepted.</p>
      {!snapshot.orientation.configured ? <p className="form-error" role="status">Orientation media is not configured yet. HR must publish an approved video before this step can complete.</p> : <>
        <div className="onboarding-stage"><span>Verified progress</span><strong>{snapshot.orientation.duration_seconds ? `${Math.floor(snapshot.orientation.verified_position_seconds / 60)} / ${Math.ceil(snapshot.orientation.duration_seconds / 60)} min` : 'Unavailable'}</strong></div>
        {snapshot.orientation.completed_at_utc ? <p className="success-notice">Orientation version {snapshot.orientation.content_version} completed at {snapshot.orientation.completed_at_utc}.</p> : <>
          {!videoUrl ? <button className="primary-button" disabled={busy} onClick={() => void loadOrientationVideo(snapshot.orientation)}>Load secure orientation</button> : <video ref={videoRef} className="orientation-video" src={videoUrl} controls playsInline preload="metadata"
            onLoadedMetadata={(event) => { if (snapshot.orientation.position_seconds > 0) event.currentTarget.currentTime = snapshot.orientation.position_seconds; }}
            onPlay={(event) => { if (progressRef.current?.sequence === 1) void deliverVideoProgress(0, true); void event; }}
            onTimeUpdate={(event) => void deliverVideoProgress(event.currentTarget.currentTime)}
            onEnded={(event) => void deliverVideoProgress(event.currentTarget.currentTime, true)} />}
          {videoError && <p role="alert" className="form-error">{videoError}</p>}
        </>}
      </>}
    </Panel>;

    return <><Panel title="Onboarding status"><div className="onboarding-stage"><span>Server-authoritative stage</span><strong>{snapshot.status.stage.replaceAll('_', ' ')}</strong></div>
      {snapshot.status.review_notes && <div className="review-notes"><strong>HR feedback</strong><p>{snapshot.status.review_notes}</p></div>}
      <ul className="onboarding-checklist">{sections.slice(0, 7).map((label, index) => <li key={label}><button className="text-button" onClick={() => setSection(index)}>{label}</button></li>)}</ul>
      {snapshot.status.stage === 'profile_pending' && <button className="primary-button" disabled={busy} onClick={() => void perform('Profile stage submitted. Required policy/orientation steps are still server checked.', () => saveJson('/api/v1/onboarding/profile-submit', 'POST', {}))}>Save profile and continue</button>}
      {snapshot.status.stage === 'rejected' && <p className="form-error">This submission was rejected. Contact HR for an authorized next step; this screen cannot reopen it.</p>}
      {snapshot.status.stage === 'ready_for_review' && <button className="primary-button" disabled={busy} onClick={() => void perform('Onboarding submitted for HR review. Dashboard access remains restricted.', () => saveJson('/api/v1/onboarding/submit', 'POST', {}))}>Submit onboarding to HR</button>}
      {snapshot.status.stage === 'hr_review' && <p className="status">Your onboarding is under review. Regular employee workspace access remains server-restricted.</p>}
      {snapshot.status.stage === 'approved' && <p className="success-notice">HR approved onboarding. The backend still enforces joining-date and account eligibility before employee workspace access.</p>}
    </Panel><Panel title="Important"><p>Information is saved to the authenticated backend, not browser local storage. Signing out remains available even with incomplete onboarding.</p></Panel></>;
  })();

  return <div className="onboarding-page"><div className="hero compact"><div><div className="hero-kicker">Secure onboarding</div><h1>Candidate journey</h1><p>Complete each section. Your latest saved data is restored from the server after sign-in.</p></div></div>
    <div className="onboarding-progress"><div className="onboarding-stage"><span>Server status</span><strong>{snapshot.status.stage.replaceAll('_', ' ')}</strong></div>
      <div className="onboarding-tabs" role="tablist" aria-label="Onboarding sections">{sections.map((label, index) => <button key={label} type="button" role="tab" aria-selected={index === section} className={index === section ? 'active' : ''} onClick={() => setSection(index)}>{index + 1}. {label}</button>)}</div>
    </div>
    {error && <p className="form-error" role="alert">{error}</p>}{notice && <p className="success-notice" role="status">{notice}</p>}
    {sectionBody}
    <div className="onboarding-actions"><button type="button" className="secondary-button" disabled={section === 0} onClick={() => setSection(Math.max(0, section - 1))}>Previous</button>
      <button type="button" className="secondary-button" disabled={section === sections.length - 1} onClick={() => setSection(Math.min(sections.length - 1, section + 1))}>Next section</button>
      <button type="button" className="text-button" onClick={() => void client.invalidateQueries({ queryKey: ['candidate-onboarding', employeeId] })}>Reload saved progress</button>
    </div>
  </div>;
}

function HrOnboarding({ role }: { role: string }) {
  const client = useQueryClient(); const canProvision = role === 'HR' || role === 'Admin';
  const queue = useQuery({ queryKey: ['onboarding-review-queue'], queryFn: loadReviewQueue, enabled: canProvision, staleTime: 0 });
  const catalogs = useQuery({ queryKey: ['onboarding-provisioning-catalogs'], enabled: canProvision, queryFn: async () => {
    const [departments, designations, offices, teams, employees] = await Promise.all([
      api<{ data: Array<Record<string, unknown>> }>('/api/v1/organization/departments?status=active&per_page=100'),
      api<{ data: Array<Record<string, unknown>> }>('/api/v1/organization/designations?status=active&per_page=100'),
      api<{ data: Array<Record<string, unknown>> }>('/api/v1/organization/offices?status=active&per_page=100'),
      api<{ data: Array<Record<string, unknown>> }>('/api/v1/organization/teams?status=active&per_page=100'),
      api<{ data: Array<Record<string, unknown>> }>('/api/v1/employee-directory?reporting_manager_eligible=1&per_page=100'),
    ]);
    return { departments: departments.data, designations: designations.data, offices: offices.data, teams: teams.data, employees: employees.data };
  }});
  const [selected, setSelected] = useState<number | null>(null); const details = useQuery({ queryKey: ['onboarding-review-details', selected], queryFn: () => loadReviewDetails(selected!), enabled: selected !== null, staleTime: 0 });
  const emptyProvisioningForm = () => ({ full_name: '', official_email: '', mobile_number: '', department_id: '', designation_id: '', office_id: '', reporting_manager_employee_id: '', team_id: '', joining_date: '', pre_onboarding_date: '', employment_type: 'Full-time' });
  const [form, setForm] = useState<RecordValue>(emptyProvisioningForm);
  const [provisionErrors, setProvisionErrors] = useState<Record<string, string[]>>({});
  const [decision, setDecision] = useState('correction_required'); const [notes, setNotes] = useState(''); const [error, setError] = useState(''); const [notice, setNotice] = useState(''); const [busy, setBusy] = useState(false);
  const submissionLock = useRef(false);
  const c = catalogs.data;
  async function perform(label: string, action: () => Promise<unknown>, refresh = true, captureProvisionErrors = false) {
    if (submissionLock.current) return;
    submissionLock.current = true;
    setBusy(true); setError(''); setNotice('');
    try { await action(); if (refresh) { await client.invalidateQueries({ queryKey: ['onboarding-review-queue'] }); await client.invalidateQueries({ queryKey: ['onboarding-review-details'] }); }
      setNotice(label);
    } catch (failure) { setError(errorText(failure)); if (captureProvisionErrors && failure instanceof ApiError) setProvisionErrors(failure.errors ?? {}); }
    finally { submissionLock.current = false; setBusy(false); }
  }
  if (!canProvision) return <Panel title="Onboarding management"><p role="alert">HR onboarding management requires an authorized HR/Admin workspace. Backend permissions remain authoritative.</p></Panel>;

  return <div className="onboarding-page"><div className="hero compact"><div><div className="hero-kicker">HR workspace</div><h1>Candidate onboarding</h1><p>Provision invitations and review only employees in your authorized scope.</p></div></div>
    {error && <p role="alert" className="form-error">{error}</p>}{notice && <p role="status" className="success-notice">{notice}</p>}
    <Panel title="Provision and invite a candidate">{catalogs.isPending ? <p role="status">Loading authorized organization records…</p> : catalogs.isError || !c ? <p role="alert">Organization data could not be verified. No invitation was created.</p> : <form className="onboarding-form" onSubmit={(event) => { event.preventDefault(); setProvisionErrors({});
      const payload = buildEmployeeProvisioningPayload(form);
      void perform('Candidate provisioned. Invitation email delivery succeeded.', async () => {
        const result = await provisionEmployee(payload);
        if (result.invitation_delivery_status !== 'sent') throw new Error('The server did not confirm invitation delivery.');
        setForm(emptyProvisioningForm());
        await Promise.all([
          client.invalidateQueries({ queryKey: ['onboarding-provisioning-catalogs'] }),
          client.invalidateQueries({ queryKey: ['role-panels'] }),
          client.invalidateQueries({ queryKey: ['role-dashboard'] }),
          client.invalidateQueries({ queryKey: ['provision-catalog'] }),
        ]);
      }, false, true);
    }}>
      <Field label="Candidate full name" value={form.full_name} onChange={(value) => setForm({ ...form, full_name: value })} required maxLength={255} error={provisionErrors.full_name?.[0]} />
      <Field label="Official email" type="email" value={form.official_email} onChange={(value) => setForm({ ...form, official_email: value })} required maxLength={254} error={provisionErrors.official_email?.[0]} />
      <Field label="Mobile number" value={form.mobile_number} onChange={(value) => setForm({ ...form, mobile_number: value })} required maxLength={32} error={provisionErrors.mobile_number?.[0]} />
      <SelectField label="Department" value={form.department_id} onChange={(value) => setForm((current) => changeProvisioningDepartment(current, value))} required options={activeProvisioningRows(c.departments).map((row) => [String(row.id), String(row.name)])} error={provisionErrors.department_id?.[0]} />
      <SelectField label="Designation" value={form.designation_id} onChange={(value) => setForm({ ...form, designation_id: value })} required options={provisioningDesignations(c.designations, form.department_id).map((row) => [String(row.id), String(row.name)])} error={provisionErrors.designation_id?.[0]} />
      <SelectField label="Office" value={form.office_id} onChange={(value) => setForm((current) => changeProvisioningOffice(current, value, c.teams))} required options={activeProvisioningRows(c.offices).map((row) => [String(row.id), `${String(row.name)}${row.city ? ` · ${String(row.city)}` : ''}`])} error={provisionErrors.office_id?.[0]} />
      <SelectField label="Reporting manager" value={form.reporting_manager_employee_id} onChange={(value) => setForm({ ...form, reporting_manager_employee_id: value })} required options={c.employees.map((row) => [String(row.id), `${String(row.name)} · ${String(row.employee_number)}`])} error={provisionErrors.reporting_manager_employee_id?.[0]} />
      <SelectField label="Team" value={form.team_id} onChange={(value) => setForm({ ...form, team_id: value })} options={provisioningTeams(c.teams, form.department_id, form.office_id).map((row) => [String(row.id), String(row.name)])} error={provisionErrors.team_id?.[0]} />
      <Field label="Joining date" type="date" value={form.joining_date} onChange={(value) => setForm({ ...form, joining_date: value })} required error={provisionErrors.joining_date?.[0]} />
      <Field label="Pre-onboarding date" type="date" value={form.pre_onboarding_date} onChange={(value) => setForm({ ...form, pre_onboarding_date: value })} required max={form.joining_date || undefined} error={provisionErrors.pre_onboarding_date?.[0]} />
      <SelectField label="Employment type" value={form.employment_type} onChange={(value) => setForm({ ...form, employment_type: value })} options={employeeEmploymentTypeOptions.map((value) => [value, value])} required error={provisionErrors.employment_type?.[0]} />
      <button className="primary-button" disabled={busy}>{busy ? 'Submitting…' : 'Create candidate and send invitation'}</button>
      <p className="status">Invitation delivery is completed only by the backend mail service. If mail configuration or delivery is unavailable, the API will return an error and the account will remain pending.</p>
    </form>}</Panel>
    <Panel title="Submitted onboarding review queue">{queue.isPending ? <p role="status">Loading scoped review queue…</p> : queue.isError ? <div><p role="alert">Review queue is unavailable or not authorized.</p><button onClick={() => void queue.refetch()}>Retry</button></div>
      : queue.data?.data.length ? queue.data.data.map((candidate) => <div className="onboarding-record" key={String(candidate.employee_id)}><strong>{String(candidate.employee_name)} · {String(candidate.employee_number)}</strong>
        <span>Submission {String(candidate.submission_version)} · {String(candidate.submitted_at_utc)}</span>
        <button className="secondary-button" type="button" onClick={() => setSelected(Number(candidate.employee_id))}>Review details</button>
      </div>) : <p>No submissions are currently assigned to this authorized review scope.</p>}</Panel>
    {selected !== null && <Panel title="Candidate review details">{details.isPending ? <p role="status">Loading scoped candidate record…</p> : details.isError ? <p role="alert">Details are unavailable or outside your review scope.</p> : details.data ? <>
      <div className="review-detail"><pre>{JSON.stringify(details.data, null, 2)}</pre></div>
      <h3>Authorized documents</h3><div className="document-row-list">{Array.isArray(details.data.documents) && (details.data.documents as DocumentItem[]).map((doc) => <div className="document-row" key={doc.id}><span>{doc.document_type.replaceAll('_', ' ')} · {doc.verification_status}</span>
        <button type="button" className="text-button" disabled={busy} onClick={() => void perform('Protected document access link prepared.', async () => { const blob = await apiBlob(`/api/v1/employees/${selected}/documents/${doc.id}/download`); const url = URL.createObjectURL(blob); const link = document.createElement('a'); link.href = url; link.target = '_blank'; link.rel = 'noopener'; link.click(); window.setTimeout(() => URL.revokeObjectURL(url), 60_000); }, false)}>Open approved document</button></div>)}</div>
      <form className="onboarding-form" onSubmit={(event) => { event.preventDefault(); void perform('Review decision saved. The candidate remains restricted until server eligibility allows access.', () => reviewOnboarding(selected, decision, notes)); }}>
        <SelectField label="Review decision" value={decision} onChange={setDecision} options={[["approved", "Approve"], ["correction_required", "Request corrections"], ["rejected", "Reject"]]} required />
        <label className="onboarding-field">Review notes<textarea value={notes} onChange={(event) => setNotes(event.target.value)} rows={4} required={decision !== 'approved'} maxLength={2000} /></label>
        <button className="primary-button" disabled={busy || (decision !== 'approved' && !notes.trim())}>{busy ? 'Saving…' : 'Record review decision'}</button>
        <button type="button" className="text-button" onClick={() => setSelected(null)}>Close review</button>
      </form>
    </> : null}</Panel>}
  </div>;
}

export function OnboardingWorkflow({ role, employeeId }: Props) {
  if (role === 'HR' || role === 'Admin') return <HrOnboarding role={role} />;
  if (employeeId === null) return <Panel title="Onboarding unavailable"><p role="alert">No employee identity is linked to this authenticated account.</p></Panel>;
  return <CandidateOnboarding employeeId={employeeId} />;
}

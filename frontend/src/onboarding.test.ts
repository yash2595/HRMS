import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  buildEmploymentClassification, onboardingDashboardAllowed, onboardingPoliciesComplete,
  onboardingSectionUnlocked, onboardingVideoComplete, parseYoutubePlaybackMessage, policyContentPath, unwrapPage, unwrapPolicies, youtubePlayerUrl,
  type Orientation, type PolicyItem,
} from './onboarding';

afterEach(() => vi.unstubAllGlobals());

describe('candidate onboarding contracts', () => {
  it('normalizes the YouTube embed origin and widgetid to match the browser origin', () => {
    expect(youtubePlayerUrl(
      'https://www.youtube.com/embed/5F9Ys0z9i0Q?rel=0&controls=0&enablejsapi=1&origin=http%3A%2F%2Flocalhost',
      'http://127.0.0.1:5173',
      12,
    )).toBe('https://www.youtube.com/embed/5F9Ys0z9i0Q?rel=0&controls=0&enablejsapi=1&origin=http%3A%2F%2F127.0.0.1%3A5173&widgetid=1&start=12');
    expect(youtubePlayerUrl('https://www.youtube.com/embed/5F9Ys0z9i0Q?origin=http%3A%2F%2Flocalhost', '')).toBe('https://www.youtube.com/embed/5F9Ys0z9i0Q?enablejsapi=1&widgetid=1');
  });

  it('keeps the YouTube ended state even when its event payload is numeric zero', () => {
    expect(parseYoutubePlaybackMessage('{"event":"onStateChange","info":0}')).toEqual({ playerState: 0, currentTime: undefined });
    expect(parseYoutubePlaybackMessage('{"event":"infoDelivery","info":{"playerState":0,"currentTime":28}}'))
      .toEqual({ playerState: 0, currentTime: 28 });
    expect(parseYoutubePlaybackMessage('{"event":"infoDelivery","info":{"currentTime":9.5,"playbackRate":1.5}}'))
      .toEqual({ playerState: undefined, currentTime: 9.5, playbackRate: 1.5 });
    expect(parseYoutubePlaybackMessage('{not json')).toBeNull();
  });

  it('sends no stale experience values for a fresher', () => {
    expect(buildEmploymentClassification({ employment_category: 'fresher', declared_experience_years: '8', previous_employer_count: '2' }))
      .toEqual({ employment_category: 'fresher' });
  });

  it('validates experienced candidates and accepts valid zero-year month totals', () => {
    expect(buildEmploymentClassification({ employment_category: 'experienced', declared_experience_years: '0', declared_experience_months: '4', previous_employer_count: '1' }))
      .toEqual({ employment_category: 'experienced', declared_experience_years: 0, declared_experience_months: 4, previous_employer_count: 1 });
    expect(() => buildEmploymentClassification({ employment_category: 'experienced', declared_experience_years: '0', declared_experience_months: '0', previous_employer_count: '1' })).toThrow();
    expect(() => buildEmploymentClassification({ employment_category: 'experienced', declared_experience_years: '2', declared_experience_months: '12', previous_employer_count: '1' })).toThrow();
  });

  it('fails closed for dashboard access until backend approval', () => {
    expect(onboardingDashboardAllowed('approved')).toBe(true);
    expect(onboardingDashboardAllowed('not_required')).toBe(true);
    for (const stage of ['password_setup', 'profile_pending', 'policies_pending', 'orientation_pending', 'ready_for_review', 'hr_review', 'rejected', 'unknown']) {
      expect(onboardingDashboardAllowed(stage)).toBe(false);
    }
  });

  it('unwraps a backend pagination envelope without inventing rows', () => {
    expect(unwrapPage<{ id: number }>({ data: [{ id: 8 }], meta: { total: 1 } })).toEqual({ data: [{ id: 8 }], meta: { total: 1 } });
    expect(unwrapPage({ error: 'unavailable' })).toEqual({ data: [] });
  });

  it('converts only the approved policy endpoint into the same-origin proxy path', () => {
    vi.stubGlobal('window', { location: { origin: 'http://127.0.0.1:5173' } });
    expect(policyContentPath('http://127.0.0.1:8000/api/v1/onboarding/policies/9/content')).toBe('/api/v1/onboarding/policies/9/content');
    expect(policyContentPath('https://attacker.invalid/api/v1/onboarding/policies/9/content')).toBeNull();
    expect(policyContentPath('javascript:alert(1)')).toBeNull();
  });

  it('unwraps backend policy envelopes and arrays cleanly', () => {
    const sample = [{
      id: 2, policy_type: 'employee_handbook', version: 'v1', sha256: 'b'.repeat(64),
      mandatory: true, accepted: false, read_completed: false, content_url: '/api/v1/onboarding/policies/2/content',
    }];
    expect(unwrapPolicies({ policies: sample })).toEqual(sample);
    expect(unwrapPolicies(sample)).toEqual(sample);
    expect(unwrapPolicies({})).toEqual([]);
  });

  it('enforces sequential password -> policies -> video -> profile step locking', () => {
    const unaccepted: PolicyItem[] = [{
      id: 1, policy_type: 'nda', version: 'v1', media_type: 'pdf', sha256: 'a'.repeat(64),
      mandatory: true, accepted: false, read_completed: false, content_url: '/api/v1/onboarding/policies/1/content',
    }];
    const accepted: PolicyItem[] = [{ ...unaccepted[0], accepted: true, read_completed: true }];
    const unfinishedVideo: Orientation = {
      configured: true, content_version: 'v1', duration_seconds: 30, max_playback_rate: 1,
      position_seconds: 10, verified_position_seconds: 10, completed_at_utc: null, content_url: '/api/v1/onboarding/orientation/content',
    };
    const finishedVideo: Orientation = { ...unfinishedVideo, completed_at_utc: '2026-12-07T10:00:00Z' };

    expect(onboardingPoliciesComplete([])).toBe(false);
    expect(onboardingPoliciesComplete(unaccepted)).toBe(false);
    expect(onboardingPoliciesComplete(accepted)).toBe(true);
    expect(onboardingVideoComplete(unfinishedVideo)).toBe(false);
    expect(onboardingVideoComplete(finishedVideo)).toBe(true);

    // Before confirming password: only step 0 accessible
    expect(onboardingSectionUnlocked(0, false, unaccepted, unfinishedVideo)).toBe(true);
    expect(onboardingSectionUnlocked(1, false, unaccepted, unfinishedVideo)).toBe(false);

    // After password, before policy accept: step 1 accessible, step 2+ blocked
    expect(onboardingSectionUnlocked(1, true, unaccepted, unfinishedVideo)).toBe(true);
    expect(onboardingSectionUnlocked(2, true, unaccepted, unfinishedVideo)).toBe(false);

    // After policy accept, before video end: step 2 accessible, step 3+ blocked
    expect(onboardingSectionUnlocked(2, true, accepted, unfinishedVideo)).toBe(true);
    expect(onboardingSectionUnlocked(3, true, accepted, unfinishedVideo)).toBe(false);

    // After full video end: profile & review unlocked
    expect(onboardingSectionUnlocked(3, true, accepted, finishedVideo)).toBe(true);
    expect(onboardingSectionUnlocked(8, true, accepted, finishedVideo)).toBe(true);
  });
});

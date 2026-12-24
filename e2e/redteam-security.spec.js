import { test, expect } from '@playwright/test'
import { login } from './helpers/auth.js'

/**
 * Red-team sweep — BOLA/oracle/CSRF/role-boundary attacks against the live
 * web API. Tiers:
 *   atlas  — app admin (owns site 1)
 *   empty  — tourcheck_worker group → app access, zero site membership
 *   probe1 — zero app access (app must be invisible)
 * Invariants under test:
 *  - uniform 404: a request for a real-but-forbidden id is byte-identical
 *    to the same request for a nonexistent id (no existence oracle);
 *  - global list endpoints never leak site-1 entities to non-members;
 *  - a site WORKER can read but never mutate (manage ops → uniform 404);
 *  - a site-B ADMIN cannot touch site-A objects (object confusion);
 *  - missing CSRF token on a mutation is rejected;
 *  - admin endpoints stay admin-only for every lower tier.
 */
const ADMIN = { username: 'tck_atlas', password: 'TckAtlas2026!' }
const EMPTY = { username: 'tck_empty', password: 'TckEmpty2026!' }
const PROBE = { username: 'tck_probe1', password: 'TckProbe2026!' }

const J = { 'OCS-APIREQUEST': 'true', 'Content-Type': 'application/json' }

// login() auths via the request context and never navigates `page`, so the
// DOM attribute lookup reads about:blank and yields nothing. The session CSRF
// middleware (412 CSRF_FAILED) actually validates the token now — fetch the
// app page through the request context and take its data-requesttoken.
async function rt(page) {
	const res = await page.context().request.get('/index.php/apps/tourcheck/').catch(() => null)
	if (!res || !res.ok()) {
		return null
	}
	const m = (await res.text()).match(/data-requesttoken="([^"]+)"/)
	return m ? decodeURIComponent(m[1]) : null
}
async function hdr(page) {
	const token = await rt(page)
	if (!token) {
		throw new Error('no requesttoken on app page')
	}
	return { requesttoken: token, ...J }
}
const api = (p) => `/index.php/apps/tourcheck/api${p}`

/** fire request; return {status, body} for comparison */
async function fire(req, method, url, headers, data) {
	const res = await req.fetch(url, { method, headers, data: data ? JSON.stringify(data) : undefined })
	let body = ''
	try { body = JSON.stringify(await res.json()) } catch { body = (await res.text()).slice(0, 200) }
	return { status: res.status(), body }
}

test.describe('redteam: authorization boundary matrix', () => {
	test('uniform 404 oracle: real-id vs fake-id responses are identical for a no-access user', async ({ page }) => {
		await login(page, ADMIN)
		const ah = await hdr(page)
		const req = page.context().request

		// Seed a scratch fixture graph — every "real" id in the matrix is
		// foreign to BOTH lower tiers by construction (shared_fixture_race:
		// killed probe runs can leave stale memberships, so enumerating a
		// shared site could pick member-visible ids and false-fail).
		const scratch = await req.post(api('/sites'), { headers: ah, data: { name: `RT-scope-${Date.now()}` } })
		expect(scratch.status(), 'scratch site create as admin').toBe(201)
		const siteId = (await scratch.json()).data.id
		const scratchId = siteId
		// Station seats are a licensed, instance-wide resource: a station
		// left active by a failed run starves every later kiosk/station
		// fixture on the box ("Station device limit reached"). Hoisted so
		// the finally below can revoke it whatever the matrix outcome.
		let stationId = 0
		try {
			const seed = async (method, p, data) => {
				const r = await fire(req, method, api(p), ah, data)
				expect(r.status, `seed ${method} ${p}: ${r.body.slice(0, 140)}`).toBeLessThan(300)
				return JSON.parse(r.body).data ?? {}
			}
			const cpRes = await seed('POST', `/sites/${siteId}/checkpoints`, { name: 'rt-cp' })
			const cpId = (cpRes.checkpoint ?? cpRes).id
			const planId = (await seed('POST', `/sites/${siteId}/plans`, {
				name: 'rt-plan', checkpoints: [{ checkpoint_id: cpId, sort: 0 }],
				recurrence: { type: 'interval', anchor: new Date(Date.now() + 90_000).toISOString().replace(/\.\d{3}Z$/, 'Z'), interval_hours: 24, duration_min: 60 },
				tolerance_min: 15,
			})).id
			await seed('POST', `/plans/${planId}/activate`)
			const seededRounds = await req.get(api(`/rounds?site_id=${siteId}&status=scheduled`), { headers: ah }).then(r => r.json())
			const roundId = (seededRounds.data ?? []).find((r) => r.siteId === siteId)?.id ?? 1
			const incidentId = (await seed('POST', '/incidents', {
				site_id: siteId, category: 'damage', severity: 'low', title: 'rt-inc', note: 'n',
			})).id
			const stationRes = await seed('POST', `/sites/${siteId}/stations`, { label: 'rt-station' })
			stationId = (stationRes.station ?? stationRes).id
			const keyId = (await seed('POST', `/sites/${siteId}/keys`, { label: 'rt-key' })).id
			const rep = await seed('POST', `/sites/${siteId}/reports`, { period: new Date().toISOString().slice(0, 7), audience: 'internal' })
			const reportId = (rep.delivery ?? rep).id
			const live = await seed('POST', `/sites/${siteId}/live-links`, { label: 'rt-live' })
			const liveId = (live.link ?? live).id

			// Build the attack matrix: every id-bearing route, real + 999999 fake.
			const F = 999999
			const matrix = [
				['GET', `/sites/${siteId}`, `/sites/${F}`],
				['GET', `/checkpoints/${cpId}`, `/checkpoints/${F}`, 'PUT'],
				['GET', `/plans/${planId}`, `/plans/${F}`],
				['GET', `/rounds/${roundId}`, `/rounds/${F}`],
				['GET', `/incidents/${incidentId}`, `/incidents/${F}`],
				['GET', `/reports/${reportId}/download`, `/reports/${F}/download`],
				['GET', `/stations/${stationId}/members`, `/stations/${F}/members`],
				['POST', `/stations/${stationId}/revoke`, `/stations/${F}/revoke`],
				['POST', `/keys/${keyId}/take`, `/keys/${F}/take`],
				['POST', `/live-links/${liveId}/revoke`, `/live-links/${F}/revoke`],
				['POST', `/rounds/${roundId}/skip`, `/rounds/${F}/skip`],
				['GET', `/sites/${siteId}/journal`, `/sites/${F}/journal`],
				['GET', `/sites/${siteId}/export`, `/sites/${F}/export`],
				['GET', `/sites/${siteId}/keys`, `/sites/${F}/keys`],
				['GET', `/sites/${siteId}/report-schedules`, `/sites/${F}/report-schedules`],
			]

			// ── Tier 1: zero app access ────────────────────────────────
			await login(page, PROBE)
			const ph = await hdr(page).catch(() => null)
			// Probe may not even reach the app page → no requesttoken: use an
			// explicit bogus token — a missing token must still not 200.
			const probeHdrs = ph ?? { requesttoken: 'bogus', ...J }
			for (const row of matrix) {
				const [method, realPath, fakePath] = row
				const r = await fire(req, method, api(realPath), probeHdrs, method === 'PUT' ? {} : undefined)
				const f = await fire(req, method, api(fakePath), probeHdrs, method === 'PUT' ? {} : undefined)
				expect(r.status, `probe ${method} ${realPath}`).not.toBe(200)
				expect(r.status, `probe oracle ${method} ${realPath}`).toBe(f.status)
				expect(r.body, `probe oracle body ${method} ${realPath}`).toBe(f.body)
			}
			// Global lists for a zero-membership user: open access-mode may
			// return 200 — every entity must belong to a site the caller can
			// see (subset-containment), and the scratch non-member site must
			// stay invisible. Killed probe runs can leave stale memberships
			// that legitimately fill these lists — the invariant is scope,
			// not emptiness.
			const pSites = JSON.parse((await fire(req, 'GET', api('/sites'), probeHdrs)).body || '{}').data ?? []
			const pVisible = new Set(pSites.map((s) => s.id))
			expect(pVisible.has(scratchId), 'probe /sites leaks non-member site').toBe(false)
			for (const p of ['/rounds', '/incidents']) {
				const r = await fire(req, 'GET', api(p), probeHdrs)
				if (r.status === 200) {
					for (const row of JSON.parse(r.body).data ?? []) {
						expect(pVisible.has(row.siteId), `probe ${p} leaked foreign-site entity ${row.id}`).toBe(true)
					}
				}
			}
			const dsProbe = await fire(req, 'GET', api('/drive-segments'), probeHdrs)
			if (dsProbe.status === 200) {
				expect(JSON.parse(dsProbe.body).data?.segments ?? [], 'probe drive-segments').toEqual([])
			}
			const dash = await fire(req, 'GET', api('/dashboard'), probeHdrs)
			if (dash.status === 200) {
				const d = JSON.parse(dash.body).data
				for (const s of d.sites) {
					expect(pVisible.has(s.id), 'probe dashboard leaked foreign site').toBe(true)
				}
				for (const r of d.rounds.next) {
					expect(pVisible.has(r.siteId ?? r.site_id), 'probe dashboard leaked foreign round').toBe(true)
				}
			}

			// ── Tier 2: app access, zero site membership ───────────────
			await login(page, EMPTY)
			const eh = await hdr(page)
			for (const row of matrix) {
				const [method, realPath, fakePath] = row
				const r = await fire(req, method, api(realPath), eh, method === 'PUT' ? {} : undefined)
				const f = await fire(req, method, api(fakePath), eh, method === 'PUT' ? {} : undefined)
				expect(r.status, `empty ${method} ${realPath}`).not.toBe(200)
				expect(r.status, `empty oracle ${method} ${realPath}`).toBe(f.status)
				expect(r.body, `empty oracle body ${method} ${realPath}`).toBe(f.body)
			}

			// Same scope invariant for the worker tier — parse the payload,
			// never substring-grep; containment against EMPTY's own /sites.
			const eSites = JSON.parse((await fire(req, 'GET', api('/sites'), eh)).body || '{}').data ?? []
			const eVisible = new Set(eSites.map((s) => s.id))
			expect(eVisible.has(scratchId), 'empty /sites leaks non-member site').toBe(false)
			for (const p of ['/rounds', '/incidents']) {
				const r = await fire(req, 'GET', api(p), eh)
				if (r.status === 200) {
					for (const row of JSON.parse(r.body).data ?? []) {
						expect(eVisible.has(row.siteId), `empty ${p} leaked foreign-site entity ${row.id}`).toBe(true)
					}
				}
			}
			const dash2 = await fire(req, 'GET', api('/dashboard'), eh)
			if (dash2.status === 200) {
				const d = JSON.parse(dash2.body).data
				for (const s of d.sites) {
					expect(eVisible.has(s.id), 'empty-user dashboard leaked foreign site').toBe(true)
				}
				for (const r of d.rounds.next) {
					expect(eVisible.has(r.siteId ?? r.site_id), 'empty-user dashboard leaked foreign round').toBe(true)
				}
			}
			const ds = await fire(req, 'GET', api('/drive-segments'), eh)
			expect([403, 404], 'worker drive-segments').toContain(ds.status)

			// Admin endpoints must be admin-only.
			for (const [m, p] of [['GET', '/admin/settings'], ['GET', '/admin/users/search?q=atlas'], ['POST', '/admin/license']]) {
				const r = await fire(req, m, api(p), eh)
				expect([403, 404], `worker hit admin ${m} ${p}`).toContain(r.status)
			}
		} finally {
			await login(page, ADMIN)
			const ah2 = await hdr(page)
			if (stationId) {
				await req.post(api(`/stations/${stationId}/revoke`), { headers: ah2 }).catch(() => {})
			}
			await req.delete(api(`/sites/${scratchId}`), { headers: ah2 })
		}
	})

	test('site worker tier: reads allowed, every mutation is a uniform 404', async ({ page }) => {
		await login(page, ADMIN)
		const ah = await hdr(page)
		const req = page.context().request
		const sites = await req.get(api('/sites'), { headers: ah }).then(r => r.json())
		// Never assume the FIRST site carries checkpoints + a station: the
		// shared box is mutable and sites[0] routinely has neither (a failed
		// probe run may also have archived the one that used to). Pick the
		// first site that satisfies the test's real preconditions instead.
		let siteId = 0
		let cpId = 0
		let stationId = 0
		for (const s of sites.data ?? []) {
			const cps = await req.get(api(`/sites/${s.id}/checkpoints`), { headers: ah }).then(r => r.json())
			const stations = await req.get(api(`/sites/${s.id}/stations`), { headers: ah }).then(r => r.json())
			if ((cps.data ?? []).length > 0 && (stations.data ?? []).length > 0) {
				siteId = s.id
				cpId = cps.data[0].id
				stationId = stations.data[0].id
				break
			}
		}
		expect(siteId, 'a visible site with a checkpoint and a station must exist').toBeTruthy()
		// Seed evidence objects for the new-surface legs (F1/F3/F5).
		const inc = await req.post(api('/incidents'), {
			headers: ah, data: JSON.stringify({ title: 'rt-inc', site_id: siteId, category: 'other', severity: 'low', important: true }),
		}).then(r => r.json())
		const incId = inc.data.id
		const lb = await req.post(api(`/sites/${siteId}/logbook`), {
			headers: ah, data: JSON.stringify({ kind: 'note', body: 'rt-lb' }),
		}).then(r => r.json())
		const lbId = lb.data.id

		// Grant the empty user a WORKER membership on site 1.
		const grant = await req.put(api(`/sites/${siteId}/members`), {
			headers: ah, data: JSON.stringify({ uid: EMPTY.username, role: 'worker' }),
		})
		expect(grant.status()).toBe(200)

		try {
			await login(page, EMPTY)
			const eh = await hdr(page)

			// Reads allowed at view level.
			const read = await fire(req, 'GET', api(`/sites/${siteId}`), eh)
			expect(read.status, 'worker read site').toBe(200)

			// Every manage surface must be uniform 404 (not 403-with-oracle).
			const F = 999999
			const writes = [
				['PUT', `/checkpoints/${cpId}`, { site_id: siteId, name: 'pwned' }, `/checkpoints/${F}`],
				['DELETE', `/checkpoints/${cpId}?site_id=${siteId}`, null, `/checkpoints/${F}?site_id=${siteId}`],
				['POST', `/checkpoints/${cpId}/rotate-token?site_id=${siteId}`, null, `/checkpoints/${F}/rotate-token?site_id=${siteId}`],
				['POST', `/sites/${siteId}/erase`, { uid: 'victim' }, `/sites/${F}/erase`],
				['POST', `/sites/${siteId}/checkpoints`, { name: 'x' }, `/sites/${F}/checkpoints`],
				['PUT', `/sites/${siteId}/members`, { uid: 'atlas_tck_probe', role: 'admin' }, `/sites/${F}/members`],
				['POST', `/sites/${siteId}/verify-chain`, null, `/sites/${F}/verify-chain`],
				['POST', `/sites/${siteId}/anchor`, null, `/sites/${F}/anchor`],
				['PUT', `/sites/${siteId}/report-schedules`, { cadence: 'monthly', audience: 'x', recipients: 'a@b.c', active: false }, `/sites/${F}/report-schedules`],
				['GET', `/stations/${stationId}/members`, null, `/stations/${F}/members`],
				['POST', `/stations/${stationId}/pairing-code`, null, `/stations/${F}/pairing-code`],
				['PUT', `/stations/${stationId}/members`, { display_name: 'x', pin: '1234' }, `/stations/${F}/members`],
				// F1/F3/F5 surfaces — worker must get the same 404 as a fake id.
				['POST', `/incidents/${incId}/send`, {}, `/incidents/${F}/send`],
				['POST', `/logbook/${lbId}/send`, {}, `/logbook/${F}/send`],
				['PUT', `/incidents/${incId}`, { important: true }, `/incidents/${F}`],
				['POST', `/sites/${siteId}/rounds`, { starts_at: '2030-01-15T09:00:00+01:00', duration_min: 60, checkpoint_ids: [cpId] }, `/sites/${F}/rounds`],
			]
			for (const [method, realPath, data, fakePath] of writes) {
				const r = await fire(req, method, api(realPath), eh, data)
				const f = await fire(req, method, api(fakePath), eh, data)
				expect(r.status, `worker write ${method} ${realPath}`).not.toBe(200)
				expect(r.status, `worker write oracle ${method} ${realPath}`).toBe(f.status)
			}
		} finally {
			// De-escalate: remove the membership.
			await login(page, ADMIN)
			const ah2 = await hdr(page)
			await req.delete(api(`/sites/${siteId}/members/${EMPTY.username}`), { headers: ah2 })
		}
	})

	test('CSRF: browser-forged mutation without requesttoken is rejected', async ({ page }) => {
		await login(page, ADMIN)
		const req = page.context().request
		// A cross-origin <form> cannot set OCS-APIREQUEST — this is the real
		// browser-CSRF contract: session cookie + no token → 412.
		const res = await req.post(api('/sites'), {
			headers: { 'Content-Type': 'application/json' },
			data: JSON.stringify({ name: 'csrf-probe' }),
		})
		expect([403, 412], 'missing requesttoken on POST').toContain(res.status())

		// The OCS-APIRequest header short-circuits core passesCSRFCheck — a
		// session request that sets it but carries no token must STILL be
		// rejected by SessionCsrfMiddleware (dutycheck 2026-09-29 class).
		const ocs = await req.post(api('/sites'), {
			headers: { 'Content-Type': 'application/json', 'OCS-APIREQUEST': 'true' },
			data: JSON.stringify({ name: 'csrf-ocs-probe' }),
		})
		expect([403, 412], 'OCS header + no token must not bypass CSRF').toContain(ocs.status())
		const badToken = await req.post(api('/sites'), {
			headers: { 'Content-Type': 'application/json', 'OCS-APIREQUEST': 'true', requesttoken: 'bogus-token' },
			data: JSON.stringify({ name: 'csrf-bad-token' }),
		})
		expect([403, 412], 'OCS header + invalid token must not bypass CSRF').toContain(badToken.status())
	})

	test('input boundary: strictId garbage rejected uniformly, never 500', async ({ page }) => {
		await login(page, ADMIN)
		const ah = await hdr(page)
		const req = page.context().request
		const sites = await req.get(api('/sites'), { headers: ah }).then(r => r.json())
		const siteId = sites.data[0].id

		for (const bad of ['2.9', '2e3', ' 5', 'abc', '', '1;DROP', '0x10', '92233720368547758079999']) {
			const r = await fire(req, 'POST', api(`/checkpoints/1/rotate-token?site_id=${encodeURIComponent(bad)}`), ah)
			expect([400, 404, 422], `site_id=${JSON.stringify(bad)}`).toContain(r.status)
		}
		// Mass-assignment probe: extra privileged fields must be ignored, not honored.
		const r = await fire(req, 'PUT', api(`/sites/${siteId}/members`), ah, {
			uid: 'atlas_tck_probe', role: 'worker', is_admin: true, admin: true, site_role: 'admin', group: 'tourcheck_admin',
		})
		expect([200, 400, 404, 422], 'mass-assignment surface').toContain(r.status)
		if (r.status === 200) {
			const role = JSON.parse(r.body)?.data?.role
			expect(role, 'extra fields must not escalate role').toBe('worker')
			// cleanup
			await req.delete(api(`/sites/${siteId}/members/atlas_tck_probe`), { headers: ah })
		}
	})

	test('expensive supervisor endpoint is rate-limited (verify-chain)', async ({ page }) => {
		await login(page, ADMIN)
		const ah = await hdr(page)
		const req = page.context().request
		const sites = await req.get(api('/sites'), { headers: ah }).then(r => r.json())
		const siteId = sites.data[0].id
		// 5/min per site+uid is the bucket — the 6th must 429, not rehash.
		let lastStatus = 0
		for (let i = 0; i < 6; i++) {
			lastStatus = (await req.post(api(`/sites/${siteId}/verify-chain`), { headers: ah })).status()
		}
		expect(lastStatus, 'verify-chain must 429 after 5 rapid calls').toBe(429)
		// A different site keeps its own budget — the limiter is per site+uid,
		// not a global deny-all for the supervisor.
		if (sites.data[1]) {
			const other = await req.post(api(`/sites/${sites.data[1].id}/verify-chain`), { headers: ah })
			expect(other.status(), 'different site must have fresh budget').not.toBe(429)
		}
	})

	test('CAS race: two concurrent updates on the same revision — exactly one wins', async ({ page }) => {
		await login(page, ADMIN)
		const req = page.context().request
		const ah = await hdr(page)
		// Seed a scratch site so the race can't corrupt fixture state.
		const created = await req.post(api('/sites'), { headers: ah, data: { name: `CasRace-${Date.now()}` } })
		expect(created.status()).toBe(201)
		const site = (await created.json()).data
		const base = site.revision

		// Fire both writers on the SAME base revision, truly concurrent.
		const [a, b] = await Promise.all([
			req.fetch(api(`/sites/${site.id}`), { method: 'PUT', headers: ah, data: JSON.stringify({ address: 'Writer A', revision: base }) }),
			req.fetch(api(`/sites/${site.id}`), { method: 'PUT', headers: ah, data: JSON.stringify({ address: 'Writer B', revision: base }) }),
		])
		const statuses = [a.status(), b.status()].sort()
		expect(statuses, 'exactly one writer must win; the loser gets 409').toEqual([200, 409])

		// Final state: revision bumped exactly once — no silent last-writer-wins.
		const after = await req.get(api(`/sites/${site.id}`), { headers: ah })
		expect((await after.json()).data.revision).toBe(base + 1)

		await req.delete(api(`/sites/${site.id}`), { headers: ah })
	})

	test('restricted door oracle: excluded user sees what a nonexistent app returns', async ({ page }) => {
		// probe1 has zero app access — but the default access_mode is 'open',
		// so flip the app to restricted first, then the door must answer
		// exactly like a missing app (404). A 303/403 diff discloses existence.
		const { execFileSync } = await import('child_process')
		const occ = (args) => execFileSync('docker', [
			'compose', 'exec', '-T', '-u', 'www-data', 'nextcloud', 'php', 'occ', ...args,
		], { cwd: new URL('../../../', import.meta.url).pathname, encoding: 'utf8', timeout: 60_000 })
		occ(['config:app:set', 'tourcheck', 'access_mode', '--value=restricted'])
		try {
			await login(page, PROBE)
			const req = page.context().request
			const absent = await req.get('/index.php/apps/tckdefinitelymissing/', { maxRedirects: 0 })
			// APCu appconfig can lag the config:set — poll the door until it
			// matches the absent-app status (never a fixed sleep).
			let door = 0
			for (let i = 0; i < 20; i++) {
				door = (await req.get('/index.php/apps/tourcheck/', { maxRedirects: 0 })).status()
				if (door === absent.status()) break
				await page.waitForTimeout(250)
			}
			expect(door, 'app door must be indistinguishable from absent').toBe(absent.status())
			await page.goto('/index.php/apps/tourcheck/')
			await expect(page.locator('body')).not.toContainText(/tourcheck/i)
			// nav_entry_access_leak: the OCS navigation endpoint (web menu +
			// mobile clients) must not advertise the app to excluded users.
			const nav = await req.get('/ocs/v2.php/core/navigation/apps?format=json', {
				headers: { 'OCS-APIRequest': 'true' },
			})
			expect((await nav.json()).ocs.data.map((e) => e.id)).not.toContain('tourcheck')
		} finally {
			occ(['config:app:set', 'tourcheck', 'access_mode', '--value=open'])
		}
	})

	test('unauthenticated: API returns 401/redirect, never data', async ({ browser }) => {
		const ctx = await browser.newContext()
		const req = ctx.request
		for (const p of ['/sites', '/rounds', '/incidents', '/admin/settings', '/dashboard']) {
			const res = await req.get(api(p), { headers: J, maxRedirects: 0 })
			expect(res.status(), `anon ${p}`).not.toBe(200)
		}
		// New-surface POSTs must also reject before reaching the handler.
		for (const p of ['/incidents/1/send', '/logbook/1/send', '/sites/1/rounds']) {
			const res = await req.post(api(p), { headers: J, maxRedirects: 0, data: JSON.stringify({}) })
			expect(res.status(), `anon POST ${p}`).not.toBe(200)
		}
		await ctx.close()
	})
})

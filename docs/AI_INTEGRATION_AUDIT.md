# AI Integration Audit & Activation Record

Date: 2026-11-15
Scope: existing JPC Portal AI features (Laravel 12 + React + MySQL)

## 1. Audit summary

| Area | Original state | Final state |
| --- | --- | --- |
| AI provider (Groq / OpenAI-compatible) | Endpoint only read `AI_ENDPOINT`, which was unset, so live calls could not resolve | Endpoint resolves `AI_ENDPOINT` → `AI_BASE_URL` → provider default; live Groq call verified |
| Report summarization | `POST /ai/reports/{report}/summarize` returned cached/empty data and required a redundant body `report_id` | Generates through `EmployeeReportSummaryService`, returns 503 when generation fails, route parameter only |
| Report content validation | Pipeline could crash on a non-existent `ReportStatus::ReadyForReview`; hardcoded score fallbacks | Per-step resilient pipeline; no hardcoded scores; moves to `under_review` only, never approves/rejects |
| Report text input | Required completed OCR only (live DB has none), so AI could not run | Falls back to the report's own narrative fields; never invents text |
| AI process endpoint | `POST /ai-processing/{report}/process` was a stub | Queues the real pipeline via `ReportAnalysisService::queue()` + `ProcessReportDocumentJob` |
| Similarity detection | Only overall score, could not persist fields, no passages | Dice score + sentence-level matched passages persisted in `matched_passages`; advisory only |
| AI chat (Admin) | Service real, endpoint wired | Verified live with real Groq and real DB evidence |
| AI chat (Employee) | Prompt did not include employee's records | Prompt now includes the employee's own tasks, reports, deadlines, and performance snapshots |
| AI insights | Service real | Verified live (performance insight generated from reports #11/#12, then probe row removed) |
| Data quality monitoring | Scanner/service existed | Live scan completed: 183 records checked, 1 issue; dashboard healthy (score 95) |
| AI health/monitoring | Reads `ai_analyses` | Live status operational, 100% success over 19 analyses |
| Productivity score | Real weighted formula | Existing performance tests pass; no seeded scores used |
| OCR | `OCR_PROVIDER=fake`, 0 completed OCR rows | Not activated — requires real OCR configuration (see §5) |
| Role access | Admin + Employee for JPC AIDE; HR/Dept Head denied by tests | Preserved; requires product decision to widen (see §5) |

## 2. Activated / repaired features

1. **Provider configuration** — `config/ai_reports.php` resolves the endpoint from `AI_ENDPOINT`, then `AI_BASE_URL`, then known provider defaults (Groq, OpenAI, OpenRouter, DeepSeek, Mistral, Together, Google/Gemini).
2. **Report summarization** — real generation via `EmployeeReportSummaryService`; saved in `ai_analyses` + `ai_summaries`; 503 on provider failure.
3. **Content validation** — `ReportAnalysisService::analyze()` is resilient per step, records errors, supports reports without a version row, and refuses to fabricate scores.
4. **Grounded text extraction** — `ReportTextExtractor` uses completed OCR when present, otherwise the report's narrative fields.
5. **Queued processing** — `queue()` sets `processing` and dispatches `ProcessReportDocumentJob`; skipped for the `sync` driver so requests are not blocked.
6. **Similarity detection** — `SimilarityService::matchingPassages()` plus persistence in `ai_similarity_results.matched_passages`; comparisons cover the same task and the same employee's other eligible reports.
7. **Employee JPC AIDE grounding** — `EmployeeAiAssistantService` now injects the authenticated employee's real tasks, reports, deadlines, and performance snapshots.
8. **Admin AI assistant** — verified live; grounded in real records and source references.
9. **AI insights** — live performance insight generation verified with real Groq output.
10. **Data quality** — live full scan and dashboard verified.
11. **AI health/monitoring** — live status, OCR list, and health endpoints backed by `ai_analyses`.

## 3. Database changes

- Added `ai_similarity_results.matched_passages` (nullable JSON).
  Migration: `2026_11_13_000001_add_matched_passages_to_ai_similarity_results.php`.
- Applied migration `2026_11_07_120000_enhance_messaging_tables` (pending on the live DB).
- No new tables were introduced for AI; all existing `ai_*` tables are reused.

## 4. Verification performed

- Live provider call through the bound `HttpAiProvider`: `PROVIDER_OK model=openai/gpt-oss-120b text={"ok":true}`.
- Live analysis of report #11: summary + validation persisted (`validation overall 0.57 / warning`).
- Live similarity: report #11 vs #12 = `19.8%`, status `normal`, persisted.
- Live Admin chat: grounded reply from real DB, conversation cleaned up.
- Live Employee chat: reply built from the employee's own report records, conversation cleaned up.
- Live Admin performance insight: generated from real reports, provenance recorded, probe row removed.
- Live data-quality scan #4: completed, 183 records checked, 1 issue; dashboard score 95.
- Backend suites: AI 95 tests / 354 assertions; AI processing/OCR/insights/performance/data-quality 37 / 344; similarity service 3 / 12.
- Full backend suite: **1067 passed, 3 failed** (`ScheduledNotificationCommandTest` deadline reminders). The class passes in isolation and with the preceding class; the failure was not reproducible and is unrelated to AI.
- Frontend: `npm run build` succeeds; `npm test` **360 / 361 passed** (one unrelated `AdminAnnouncementsPage` timeout, which passes in isolation).

## 5. Remaining configuration / issues

1. **OCR is not activated.** `OCR_PROVIDER=fake`, and the live DB has 0 completed OCR rows. Set `OCR_PROVIDER=google_vision` with `GOOGLE_VISION_API_KEY` (or a Tesseract deployment) to enable document OCR. Until then, AI uses report narrative fields.
2. **JPC AIDE role scope.** Current middleware/config allow only Admin and Employee; HR and Department Head are explicitly denied by existing tests and navigation. Widening to Dean/HR/Department Head needs an explicit product/security decision.
3. **Provider environment.** Groq works through provider defaults (`AI_PROVIDER=groq`, `AI_API_KEY`, `AI_MODEL`). `AI_BASE_URL`, `AI_REPORT_*`, and Google Vision variables are not set in `.env`; they are documented in `.env.example`.
4. **Full-suite flake.** The 3 scheduled-notification failures appear order/time dependent, not reproducible in isolation. Worth stabilising separately.
5. **Advisory-only guarantees.** AI never auto-approves/rejects reports and never labels similarity as confirmed plagiarism; all outputs require human review.

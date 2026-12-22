<?php

use CoderStudios\DoInterview\Documents\Readers\DocxReader;
use CoderStudios\DoInterview\Documents\Readers\PdfParserReader;

return [

    /*
    | The pipeline profile in use. A profile names one driver, model and effort per stage
    | (build.md section 4). Switching a model is an environment change; switching a vendor
    | is a new driver plus a profile entry.
    */
    'profile' => env('DO_INTERVIEW_PROFILE', 'default'),

    'profiles' => [
        'default' => [
            // DO_INTERVIEW_REASONING_DRIVER=fake makes research, the brief and the feedback call
            // nothing, for offline development. Effort is one of low, medium, high, xhigh, max and
            // is always sent. Research is only run when `research.enabled` is on (see below).
            'research' => ['driver' => env('DO_INTERVIEW_RESEARCH_DRIVER', env('DO_INTERVIEW_REASONING_DRIVER', 'claude')), 'model' => env('DO_INTERVIEW_RESEARCH_MODEL', 'claude-sonnet-5-5'), 'effort' => env('DO_INTERVIEW_RESEARCH_EFFORT', 'medium')],
            'brief' => ['driver' => env('DO_INTERVIEW_REASONING_DRIVER', 'claude'), 'model' => env('DO_INTERVIEW_BRIEF_MODEL', 'claude-opus-5-5'), 'effort' => env('DO_INTERVIEW_BRIEF_EFFORT', 'medium')],
            'voice' => ['driver' => env('DO_INTERVIEW_VOICE_DRIVER', 'openai-live')],
            'debrief' => ['driver' => env('DO_INTERVIEW_REASONING_DRIVER', 'claude'), 'model' => env('DO_INTERVIEW_DEBRIEF_MODEL', 'claude-opus-5-5'), 'effort' => env('DO_INTERVIEW_DEBRIEF_EFFORT', 'high')],
        ],
    ],

    'providers' => [
        'openai-live' => [
            'api_key' => env('OPENAI_API_KEY'),
            'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
            'model' => env('DO_INTERVIEW_VOICE_MODEL', 'gpt-live-1.1'),
            // The only British voice in GPT-Live's voice table (November 2026).
            'voice' => env('DO_INTERVIEW_VOICE', 'vesper'),
            'timeout' => 15,
            // Seconds allowed for the server to end a session and hear that it closed.
            'end_timeout' => 10,
            // List price, US dollars per active minute, billed per second. Used for estimates only.
            'price_per_minute_usd' => 0.05,
        ],

        'claude' => [
            'api_key' => env('ANTHROPIC_API_KEY'),
            'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com/v1'),
            // The API version the driver was written against. Changing it can change the API's rules.
            'version' => '2026-10-21',
            // Seconds allowed for one answer. A long report at a high effort can take minutes, so a
            // job that makes this call needs a longer timeout of its own (and twice this for a retry).
            'timeout' => (int) env('DO_INTERVIEW_CLAUDE_TIMEOUT', 180),
            'connect_timeout' => 10,
            // The most the model may write in one answer, thinking included.
            'max_tokens' => (int) env('DO_INTERVIEW_CLAUDE_MAX_TOKENS', 16000),
            // One more try after a rate limit or a server error: wait this long, or as long as the
            // API asks, up to the maximum.
            'retry_wait_seconds' => 2,
            'retry_max_wait_seconds' => 20,
            // When Claude's safety checks decline a request, let the API retry it once on the model
            // Anthropic recommends for that kind of refusal (a beta feature of Claude's API). The run's
            // row records the model that answered. Set to false to turn this off.
            'fallbacks' => (bool) env('DO_INTERVIEW_CLAUDE_FALLBACKS', true),
            // Web search, used by research. `type` is the version of Claude's web search tool
            // (platform.claude.com/docs/en/agents-and-tools/tool-use/web-search-tool, read on
            // 15 December 2026). `price_per_search` is the list price in US dollars, for estimates
            // only: searches are billed on top of tokens. `max_resumes` is how many times a search
            // that the API paused is carried on.
            'web_search' => [
                'type' => env('DO_INTERVIEW_CLAUDE_WEB_SEARCH_TOOL', 'web_search_20260318'),
                'price_per_search' => 0.01,
                'max_resumes' => 3,
            ],
            /*
            | ESTIMATES. List prices in US dollars per million tokens, from
            | platform.claude.com/docs/en/about-claude/pricing on 14 December 2026. They are used only
            | to estimate the cost of a run; the bill is the provider's. A model with no entry here
            | gets no estimate. Check them when you change a model.
            */
            'currency' => 'USD',
            'prices' => [
                'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'cache_write' => 5.00, 'cache_read' => 0.20],
                'claude-opus-5' => ['input' => 5.00, 'output' => 25.00, 'cache_write' => 6.25, 'cache_read' => 0.50],
                'claude-opus-4-8' => ['input' => 5.00, 'output' => 25.00, 'cache_write' => 6.25, 'cache_read' => 0.50],
                'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_write' => 2.50, 'cache_read' => 0.10],
                'claude-sonnet-5' => ['input' => 2.00, 'output' => 10.00, 'cache_write' => 2.50, 'cache_read' => 0.20],
                'claude-haiku-5-5' => [
                    'input' => 0.10, 'output' => 0.50, 'cache_write' => 0.125, 'cache_read' => 0.01,
                    // A prompt over this many tokens is billed at the higher prices.
                    'long_prompt' => ['over_tokens' => 100000, 'input' => 0.50, 'output' => 2.50, 'cache_write' => 0.625, 'cache_read' => 0.05],
                ],
            ],
        ],
    ],

    /*
    | Scenarios and prompt templates are the product's own content, so they live in the host
    | app, not in this public package. Each path is searched in order; the first match wins.
    | The package's own examples are always searched last, so a fresh install runs; set
    | `examples` to false to require the host's content. Layout under each path:
    |   scenarios/{name}.json
    |   prompts/{driver}/{template}.blade.php   e.g. prompts/gpt-live/interviewer.blade.php
    |                                           or prompts/claude/debrief.blade.php
    | DO_INTERVIEW_CONTENT_PATH points the host's path elsewhere, such as a private content repo.
    */
    'content' => [
        'paths' => [
            env('DO_INTERVIEW_CONTENT_PATH', resource_path('do-interview')),
        ],
        'examples' => (bool) env('DO_INTERVIEW_CONTENT_EXAMPLES', true),
    ],

    /*
    | The queue the package's jobs go on. Null uses the connection's default queue.
    */
    'queue' => env('DO_INTERVIEW_QUEUE'),

    /*
    | The server-side stop. When a session's time is up the server ends it at the provider, whatever
    | the page is doing. A delayed job does this at the deadline plus the grace, and the scheduled
    | command `do-interview:end-overdue` does the same every minute, in case a job was lost. The
    | grace lets the page's own close arrive first. If the provider can't be reached, the command
    | keeps trying for `give_up_after_seconds` past the deadline.
    */
    'stop' => [
        'grace_seconds' => (int) env('DO_INTERVIEW_STOP_GRACE_SECONDS', 15),
        'give_up_after_seconds' => (int) env('DO_INTERVIEW_STOP_GIVE_UP_AFTER_SECONDS', 600),
    ],

    /*
    | The transcript. The provider keeps none, so the page posts each turn of the conversation to
    | the server as it is spoken. These limits bound what one session can store.
    */
    'transcript' => [
        'max_turns' => 400,
        'max_turn_characters' => 4000,
        'max_turns_per_post' => 50,
        'posts_per_minute' => 60,
        // Turns are still taken for this long after a session ends, so its last words arrive.
        'accept_after_end_seconds' => 60,
    ],

    /*
    | The pipeline's pages: intake, the interview and its feedback. Every one of them sits in this
    | route group. Put the host's own checks here as middleware: login (the default), and a parent's
    | permission for a 16 or 17-year-old. DO_INTERVIEW_ROUTES_MIDDLEWARE takes a comma-separated
    | list. An interview always belongs to a signed-in user. Whether a person has the credit or the
    | allowance for an interview is not middleware: the host binds a SessionGate for that, and
    | until it does every interview is refused (README, "The session gate").
    |
    | Off until the host sets DO_INTERVIEW_ROUTES=true, so that updating the package never opens a
    | page the host has not put its checks on.
    */
    'routes' => [
        'enabled' => (bool) env('DO_INTERVIEW_ROUTES', false),
        'prefix' => env('DO_INTERVIEW_ROUTES_PREFIX', 'interviews'),
        'middleware' => array_values(array_filter(array_map('trim', explode(',', (string) env('DO_INTERVIEW_ROUTES_MIDDLEWARE', 'web,auth'))))),
    ],

    /*
    | Intake: the person names the job and pastes the advert and their CV. Text only, unless the
    | host switches CV upload on (see `upload`).
    */
    'intake' => [
        // The scenarios a person may choose from, by name (see `content`). With one, no choice is shown.
        'scenarios' => array_values(array_filter(array_map('trim', explode(',', (string) env('DO_INTERVIEW_INTAKE_SCENARIOS', 'job-interview'))))),
        // The length of an interview in minutes. Null uses the scenario's own length.
        'minutes' => env('DO_INTERVIEW_MINUTES'),
        // Which of advert, cv and worries must be filled in. The organisation and the role always must.
        'required' => ['advert'],
        // Limits in characters, after control characters are removed.
        'max_text_characters' => 20000,     // the advert, and the CV
        'max_worries_characters' => 2000,
        // Names the wording of the form's "I understand" statements. Change it when you change
        // that wording in a published view, so the record shows who agreed to what.
        'consent_version' => env('DO_INTERVIEW_CONSENT_VERSION', '2026-12'),
        // How many interviews one person may set up in an hour.
        'per_hour' => (int) env('DO_INTERVIEW_INTAKE_PER_HOUR', 10),

        /*
        | CV upload. Off by default: with it off the form takes pasted text only and a file sent
        | with it is ignored. With it on, the text is read out of the file and the file is never
        | stored. Each file is read in a separate PHP process with the time and memory limits
        | below, so `proc_open` must be allowed and a command-line `php` must be installed.
        */
        'upload' => [
            'enabled' => (bool) env('DO_INTERVIEW_CV_UPLOAD', false),
            // The biggest file taken. PHP's own `upload_max_filesize` and `post_max_size` apply
            // first, so the form states whichever is lower.
            'max_kilobytes' => (int) env('DO_INTERVIEW_CV_MAX_KILOBYTES', 2048),
            'max_pages' => (int) env('DO_INTERVIEW_CV_MAX_PAGES', 10),
            // The reading process is stopped after this many seconds, and may use this much memory.
            'seconds' => 15,
            'memory' => '256M',
            // The command-line PHP binary. Null finds it; set it if the wrong one is found.
            'php' => env('DO_INTERVIEW_PHP_BINARY'),
            // The reader for each kind of file. A kind is offered only if its reader can work
            // here: PDF needs `composer require smalot/pdfparser`, Word needs PHP's zip and
            // xmlreader extensions. Set a kind to null to switch it off, or name a class of your
            // own that implements Contracts\DocumentReader.
            'readers' => [
                'pdf' => PdfParserReader::class,
                'docx' => DocxReader::class,
            ],
        ],
    ],

    /*
    | A session on an interview: the spoken conversation itself. Every start opens a paid voice
    | session, so starts are limited per person. A session runs for what the host's gate grants,
    | and never longer than `max_seconds` whatever the gate says. The server ends it at its time
    | (see `stop`).
    */
    'session' => [
        'max_seconds' => (int) env('DO_INTERVIEW_SESSION_MAX_SECONDS', 1800),
        'starts_per_hour' => (int) env('DO_INTERVIEW_SESSION_STARTS_PER_HOUR', 10),
        // The interviewer has no clock, so the page sends it notes about the time (README, "Time
        // running out"). The spike's page does the same.
        //
        // The wind-down: this many seconds before the end the interviewer is told, silently, to let
        // the candidate finish, ask nothing new and close. In a long session it comes earlier: a
        // tenth of the session before the end, when that is more. 0 switches it off.
        'warn_seconds_before_end' => (int) env('DO_INTERVIEW_SESSION_WARN_SECONDS', 60),
        // The order to close: this many seconds before the end the interviewer is instructed to
        // say a short closing now, breaking in politely if the candidate is still speaking. It
        // is what gets the closing said inside the time. 0 switches it off.
        'close_seconds_before_end' => (int) env('DO_INTERVIEW_SESSION_CLOSE_SECONDS', 20),
        // Silent time checks at half and three quarters of the way through, so the interviewer
        // can drop follow-ups while that still helps.
        'time_checks' => (bool) env('DO_INTERVIEW_SESSION_TIME_CHECKS', true),
    ],

    /*
    | The monthly allowance gate, for a free edition. It is used only by a host that binds
    | Sessions\MonthlyAllowanceGate as its session gate (README, "The monthly allowance gate").
    | The numbers are the host's own and have no defaults: until the sessions and the budget are
    | both set, that gate refuses everyone.
    */
    'allowance' => [
        // How many sessions one person may have in a calendar month.
        'sessions_per_user_per_month' => env('DO_INTERVIEW_FREE_SESSIONS'),
        // Every session is this long, in minutes. Null gives the length that was asked for.
        'session_minutes' => env('DO_INTERVIEW_FREE_MINUTES'),
        // The most the whole site's AI calls may cost in a calendar month before the gate stops
        // giving sessions out, as a plain number in `currency`. It is compared with the estimates
        // in iv_provider_runs, which are in the currency of the prices in this file: US dollars
        // unless you changed them. Nothing converts between currencies.
        'monthly_budget' => env('DO_INTERVIEW_FREE_BUDGET'),
        'currency' => env('DO_INTERVIEW_FREE_BUDGET_CURRENCY', 'USD'),
        // A session that ends sooner than this many seconds is not counted: the microphone or the
        // connection failed, most likely. 0 counts every session the provider started.
        'free_under_seconds' => 60,
    ],

    /*
    | A "Powered by" line under the intake form and the feedback. Off by default. The address goes
    | out exactly as written here, and the link sends no referrer, so it tells the other site
    | nothing about the person or the page they were on.
    */
    'powered_by' => [
        'enabled' => (bool) env('DO_INTERVIEW_POWERED_BY', false),
        'label' => env('DO_INTERVIEW_POWERED_BY_LABEL', 'Powered by DoInterviews'),
        // A web address. With none, the line is shown as plain words.
        'url' => env('DO_INTERVIEW_POWERED_BY_URL'),
    ],

    /*
    | The brief: an interview's questions, written by a model from what the person pasted and then
    | checked in code. A queued job writes it; the scheduled command `do-interview:write-briefs` is
    | its backstop, so the host's scheduler must be running. If no usable brief can be had, the
    | interview gets the scenario's own questions and `iv_briefs.source` says `fallback`.
    */
    'brief' => [
        // How many questions an interview gets: its minutes divided by this, within the two limits.
        'minutes_per_question' => 2,
        'min_questions' => 3,
        'max_questions' => 12,
        // Limits on what the model writes. A question or follow-up over its limit is dropped, not
        // trimmed: the brief becomes the interviewer's instructions, and it was written after
        // reading a stranger's CV.
        'max_question_characters' => 300,
        'max_probe_characters' => 200,
        'max_probes' => 3,
        // How many workers may take one brief on. The second only happens when the first died.
        'max_attempts' => 2,
        // A worker that has held a brief this long without finishing is taken to have died.
        'stale_after_seconds' => 600,
        // Seconds the queued job may run: two asks of the model, each up to the provider's timeout.
        // With research on, `research.job_seconds` is added to this and to `stale_after_seconds`.
        'job_timeout' => 420,
    ],

    /*
    | Research. Before an interview's questions are written, a model can search the web for the
    | organisation and the role and write a short pack: facts, each with the page it came from, how
    | the interview is likely to run, and typical questions. Only the organisation, the role and
    | the scenario's name are sent, never the advert or the CV, so a pack is stored and shared by
    | everyone who asks about the same job for `cache_days`. The pages a pack came from are shown
    | to the person. Research never holds an interview up: if it fails or runs out of time, the
    | questions are written without it.
    |
    | Off until the host sets DO_INTERVIEW_RESEARCH=true: it sends what a person typed to a web
    | search and it costs money (tokens, plus a charge per search).
    */
    'research' => [
        'enabled' => (bool) env('DO_INTERVIEW_RESEARCH', false),
        // The most web searches one research call may make, from 1 to 10.
        'max_searches' => (int) env('DO_INTERVIEW_RESEARCH_MAX_SEARCHES', 5),
        // How long a pack is reused for the same organisation, role and scenario.
        'cache_days' => (int) env('DO_INTERVIEW_RESEARCH_CACHE_DAYS', 14),
        // Seconds allowed for the search itself.
        'timeout' => (int) env('DO_INTERVIEW_RESEARCH_TIMEOUT', 90),
        // Seconds added to the brief job's timeout, and to the time after which its worker is
        // taken to have died, when research is on. A job that runs out of time is tried once
        // more, without research.
        'job_seconds' => 300,
        // Limits on the pack. A fact over its limit is cut; one with no source is dropped.
        'max_facts' => 12,
        'max_fact_characters' => 300,
        'max_questions' => 8,
    ],

    /*
    | Audio. The package stores no audio. With `download` on, the interview's page records the
    | conversation in the browser's own memory and offers it to the person as a file when the
    | interview ends. Nothing is uploaded, and the recording is gone once they download it, skip
    | it or leave the page.
    */
    'audio' => [
        'download' => (bool) env('DO_INTERVIEW_AUDIO_DOWNLOAD', false),
    ],

    /*
    | How long an interview's content is kept (what was typed and pasted, the questions, the
    | transcript and the feedback): hours for an interview the person did not ask to save, days for
    | one they did, counted from the end of its last session, or from when it was made if it never
    | ran. A session that belongs to no interview (the spike's) is kept for the shorter period.
    | The scheduled command `do-interview:prune` does the deleting, so the host's scheduler must be
    | running. These are the package's defaults; each host sets its own.
    */
    'retention' => [
        'unsaved_hours' => (int) env('DO_INTERVIEW_RETENTION_UNSAVED_HOURS', 24),
        'saved_days' => (int) env('DO_INTERVIEW_RETENTION_SAVED_DAYS', 90),
    ],

    /*
    | Feedback (the debrief). When a session ends, a queued job scores the transcript against the
    | brief's rubric and writes a report. The scheduled command `do-interview:write-debriefs` is its
    | backstop and makes the second attempt after a failure, so the host's scheduler must be running.
    */
    'debrief' => [
        // Set to false to write no feedback at all, as the first voice spike did.
        'enabled' => (bool) env('DO_INTERVIEW_DEBRIEF', true),
        // Fewer words than this from the person is too little to judge: no AI call is made.
        'min_words' => (int) env('DO_INTERVIEW_DEBRIEF_MIN_WORDS', 40),
        // Counted in code as filler words, as whole words or phrases. Words with an ordinary meaning
        // ("like", "so", "kind of") are left out, because counting them marks down normal speech.
        'fillers' => ['um', 'umm', 'uh', 'er', 'erm', 'ah', 'hmm', 'you know', 'i mean'],
        // An interviewer turn made only of these, and of listening sounds such as "mm-hmm" (found
        // however they are spelt or cut off), is left out of what the feedback reads, and the
        // person's speech on either side of it is joined back into one turn. The stored
        // transcript is not changed.
        'acknowledgements' => ['yeah', 'yes', 'yep', 'okay', 'ok', 'right', 'alright', 'all right', 'sure', 'i see', 'got it', 'uh-huh', 'thank you', 'thanks', "you're welcome", 'welcome', 'no problem'],
        // The page's last words can arrive just after a session ends, so the job waits this long.
        'wait_seconds' => 10,
        // How many times a debrief is tried before it is marked as failed.
        'max_attempts' => 2,
        // A worker that has held a debrief for this long is taken to have died. Keep it longer than
        // job_timeout.
        'stale_after_seconds' => 900,
        // Seconds the job may run. The model can be asked twice (once more if a quote was not in the
        // transcript), and each ask can take a few minutes. The queue connection's `retry_after`
        // must be longer than this.
        'job_timeout' => 840,
        // The most transcript sent to the model, in characters. It bounds what one debrief can cost.
        'max_transcript_characters' => 80000,
    ],

    /*
    | The package's tables (all prefixed iv_) are migrated from the package by `php artisan migrate`.
    | Set this to false only if you publish the migrations (tag do-interview-migrations) to edit
    | them; otherwise both copies would run.
    */
    'migrations' => (bool) env('DO_INTERVIEW_MIGRATIONS', true),

    /*
    | The M0 voice spike: a five-minute interview from a fixed brief. Off unless switched on.
    | The page calls a paid API on every start, so keep it behind login (the default) in any
    | shared environment. DO_INTERVIEW_SPIKE_MIDDLEWARE takes a comma-separated list.
    */
    'spike' => [
        'enabled' => (bool) env('DO_INTERVIEW_SPIKE', false),
        'prefix' => env('DO_INTERVIEW_SPIKE_PREFIX', 'interview-spike'),
        'middleware' => array_values(array_filter(array_map('trim', explode(',', (string) env('DO_INTERVIEW_SPIKE_MIDDLEWARE', 'web,auth'))))),
        'max_seconds' => (int) env('DO_INTERVIEW_SPIKE_MAX_SECONDS', 300),
        'starts_per_hour' => (int) env('DO_INTERVIEW_SPIKE_STARTS_PER_HOUR', 10),
        // A scenario name from the content paths above.
        'scenario' => env('DO_INTERVIEW_SPIKE_SCENARIO', 'sample-apprenticeship'),
    ],

];

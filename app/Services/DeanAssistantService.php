<?php

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Setting;

/**
 * ICOTAS Assistant — rule-based conversational helper for Deans and
 * Academic Heads.
 *
 * This is a transparent, deterministic NLU engine (keyword scoring +
 * pattern matching) in the same spirit as AIEngine (rule-v1.x): every
 * answer is either drawn live from the database or is a documented
 * navigation/how-to reply. No external AI service is contacted and no
 * student-identifying data is ever returned.
 *
 * Response contract (array):
 *   text    string            Markdown-lite reply (bold, bullets, tables)
 *   actions array<int,array>  [{label, url}] quick deep-links
 *   chips   array<int,string>  Suggested follow-up prompts
 *   intent  string             Matched intent key (for audit/testing)
 */
final class DeanAssistantService
{
    private ?int $deptId;
    private bool $demo;

    public function __construct()
    {
        $this->deptId = Auth::scopeDepartmentId();
        $this->demo = Setting::demoMode();
    }

    /**
     * Main entry: turn a free-text message into an assistant reply.
     */
    public function respond(string $message): array
    {
        $message = trim(mb_substr($message, 0, 500));
        if ($message === '') {
            return $this->wrap('Please type a question and I will pull the answer from your ICOTAS data.', 'empty');
        }

        $intent = $this->detectIntent($message);

        try {
            $reply = $this->handle($intent, $message);
        } catch (\Throwable $e) {
            error_log('ICOTAS assistant failed (' . $intent . '): ' . $e->getMessage());
            $reply = $this->wrap('I could not finish that lookup. Please try again, or open the page directly from the sidebar.', 'error');
        }

        return $reply;
    }

    /* ==================================================================
     * Intent detection
     * ================================================================== */

    private function detectIntent(string $m): string
    {
        $t = mb_strtolower($m);

        $exact = [
            '/^(hi|hello|hey|good (morning|afternoon|evening)|kumusta|kamusta)\b/u' => 'greeting',
            '/^(help|what can you do|commands|menu)\b/' => 'help',
            '/^(thanks|thank you|salamat|ty)\b/' => 'thanks',
            '/^(bye|goodbye|exit)\b/' => 'thanks',
        ];
        foreach ($exact as $pattern => $intent) {
            if (preg_match($pattern, $t)) {
                return $intent;
            }
        }

        // Possessive/self patterns outrank generic keyword matches.
        if (preg_match('/\bmy (department|account|profile|scope|role|data)\b/', $t) || preg_match('/\bwho am i\b/', $t)) {
            return 'my_role';
        }

        // Scored keyword matching — first strong match wins.
        $intents = [
            'average_rating'      => ['average rating', 'overall rating', 'average score', 'how is the rating', 'rating average', 'current average', 'mean rating', 'gaano', 'score ng', 'performance overall'],
            'at_risk'             => ['at risk', 'needs attention', 'need attention', 'needs improvement', 'requires attention', 'require attention', 'struggling', 'lowest rated', 'worst instructor', 'declining', 'who needs help', 'low performing', 'underperforming', 'bad rating', 'falling behind'],
            'top_instructors'     => ['top instructor', 'best instructor', 'highest rated', 'best performing', 'who is the best', 'excellent instructor'],
            'open_sessions'       => ['open session', 'active session', 'active qr', 'running session', 'live session', 'qr session', 'sessions are open', 'open na'],
            'participation'       => ['participation', 'response rate', 'how many responded', 'response count', 'submission rate', 'nakasummit', 'sumali'],
            'sentiment'           => ['sentiment', 'how do students feel', 'student feeling', 'feedback mood', 'positive feedback', 'negative feedback', 'mood'],
            'themes'              => ['theme', 'common feedback', 'recurring', 'what do students say', 'feedback about', 'comments about', 'topics'],
            'recommendations'     => ['recommendation', 'suggestion', 'improvement', 'advice for', 'coaching', 'gabay'],
            'predictions'         => ['prediction', 'forecast', 'trend', 'early warning', 'risk level', 'next semester', 'magiging'],
            'pending_students'    => ['pending', 'not yet submitted', 'havent submitted', 'have not submitted', 'who has not', 'hindi pa', 'walang response'],
            'count_instructors'   => ['how many instructor', 'instructor count', 'number of instructor', 'list of instructor', 'ilang instructor'],
            'count_students'      => ['how many student', 'student count', 'number of student', 'ilang student', 'enrolled student'],
            'reports'             => ['report', 'export', 'csv', 'pdf', 'download', 'print'],
            'survey_help'         => ['survey', 'questionnaire', 'question', 'likert', 'build a survey', 'create survey', 'new survey'],
            'session_help'        => ['create a session', 'open a session', 'generate qr', 'new qr', 'start an evaluation', 'qr code'],
            'user_help'           => ['create account', 'add user', 'new account', 'add instructor', 'add student', 'enroll', 'reset password', 'deactivate'],
            'academic_help'       => ['department', 'program', 'course', 'section', 'schedule', 'semester', 'academic year', 'teaching load', 'enrollment'],
            'demo_help'           => ['demo data', 'demonstration', 'reset demo', 'generate demo', 'sample data'],
            'settings_help'       => ['setting', 'configuration', 'threshold', 'privacy', 'turn on', 'turn off', 'enable', 'disable'],
            'my_role'             => ['my account', 'my profile', 'who am i', 'my department', 'my scope'],
            'audit'               => ['audit', 'who did', 'activity log', 'recent activity', 'last change'],
            'notifications'       => ['notification', 'alert', 'badge', 'bell'],
        ];

        // Navigation intents: "open X", "go to X", "show me X"
        $navMap = [
            'dashboard'        => ['dashboard', 'home page', 'main page', 'overview'],
            'analytics'        => ['analytics', 'teaching analytics', 'statistics page', 'charts'],
            'ai'               => ['ai insight', 'ai-assisted', 'insights page'],
            'predictions'      => ['predictive', 'predictions page', 'trend page'],
            'recommendations'  => ['recommendations page', 'recommendation page'],
            'surveys'          => ['survey builder', 'surveys page', 'questionnaire page'],
            'assignments'      => ['assignment', 'assignments page'],
            'sessions'         => ['qr sessions', 'sessions page', 'session list'],
            'observations'     => ['observation', 'class observation'],
            'uat'              => ['uat', 'acceptance test', 'iso'],
            'users'            => ['user management', 'users page', 'all users', 'accounts page'],
            'administrators'   => ['administrator', 'admin account', 'dean account'],
            'departments'      => ['departments page', 'department list'],
            'programs'         => ['programs page', 'program list'],
            'courses'          => ['courses page', 'course list'],
            'sections'         => ['sections page', 'section list'],
            'schedules'        => ['schedule', 'class schedule'],
            'enrollments'      => ['enrollment', 'enrolled student'],
            'reports'          => ['reports page', 'report center'],
            'audit'            => ['audit log', 'audit trail'],
            'settings'         => ['settings page', 'system settings'],
            'demo'             => ['demo page', 'demonstration page'],
            'notifications'    => ['notifications page', 'notification list'],
        ];

        if (preg_match('/\b(open|go to|goto|show me|bring me|navigate|take me to|where is|where can i find)\b/', $t)) {
            foreach ($navMap as $target => $keywords) {
                foreach ($keywords as $kw) {
                    if (str_contains($t, $kw)) {
                        return 'nav_' . $target;
                    }
                }
            }
        }
        // Also allow bare page names ("dashboard", "survey builder")
        foreach ($navMap as $target => $keywords) {
            if (in_array($t, $keywords, true)) {
                return 'nav_' . $target;
            }
        }

        $best = 'unknown';
        $bestScore = 0;
        foreach ($intents as $intent => $keywords) {
            $score = 0;
            foreach ($keywords as $kw) {
                if (str_contains($t, $kw)) {
                    $score += str_contains($t, $kw . ' ') || str_ends_with($t, $kw) ? 3 : 2;
                }
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $intent;
            }
        }
        return $bestScore >= 2 ? $best : 'unknown';
    }

    /* ==================================================================
     * Intent handlers
     * ================================================================== */

    private function handle(string $intent, string $message): array
    {
        return match (true) {
            $intent === 'greeting'          => $this->greeting(),
            $intent === 'help'              => $this->help(),
            $intent === 'thanks'            => $this->thanks(),
            $intent === 'average_rating'    => $this->averageRating(),
            $intent === 'at_risk'           => $this->atRisk(),
            $intent === 'top_instructors'   => $this->topInstructors(),
            $intent === 'open_sessions'     => $this->openSessions(),
            $intent === 'participation'     => $this->participation(),
            $intent === 'sentiment'         => $this->sentiment(),
            $intent === 'themes'            => $this->themes(),
            $intent === 'recommendations'   => $this->recommendations(),
            $intent === 'predictions'       => $this->predictions(),
            $intent === 'pending_students'  => $this->pending(),
            $intent === 'count_instructors' => $this->countRole('instructor'),
            $intent === 'count_students'    => $this->countRole('student'),
            $intent === 'reports'           => $this->reports(),
            $intent === 'survey_help'       => $this->surveyHelp(),
            $intent === 'session_help'      => $this->sessionHelp(),
            $intent === 'user_help'         => $this->userHelp(),
            $intent === 'academic_help'     => $this->academicHelp(),
            $intent === 'demo_help'         => $this->demoHelp(),
            $intent === 'settings_help'     => $this->settingsHelp(),
            $intent === 'my_role'           => $this->myProfile(),
            $intent === 'audit'             => $this->audit(),
            $intent === 'notifications'     => $this->notifications(),
            str_starts_with($intent, 'nav_') => $this->navigate(substr($intent, 4)),
            default                          => $this->fallback($message),
        };
    }

    /* ---------------- Conversation basics ---------------- */

    private function greeting(): array
    {
        $user = Auth::user();
        $name = $user['first_name'] ?? 'Dean';
        $scope = $this->scopeLabel();
        return $this->wrap(
            "**Good day, {$name}!** I am your ICOTAS Assistant. I can answer questions from your live data and take you anywhere in the system.\n\n" .
            "You are viewing the **{$scope}** scope. Try asking:\n" .
            "- *What is the average rating?*\n- *Which instructors need attention?*\n- *Show open QR sessions*",
            'greeting',
            [],
            ['Average rating', 'Instructors needing attention', 'Open QR sessions', 'Participation rate', 'What can you do?']
        );
    }

    private function help(): array
    {
        return $this->wrap(
            "**Here is what I can do for you:**\n\n" .
            "**Live data questions**\n" .
            "- Average rating · participation rate · sentiment breakdown\n" .
            "- Instructors needing attention · top performers\n" .
            "- Open QR sessions · pending students · theme analysis\n" .
            "- Instructor / student counts · recent audit activity\n\n" .
            "**Navigation** — say *open dashboard*, *go to survey builder*, *show users*, etc.\n\n" .
            "**How-to guidance** — creating surveys, opening QR sessions, managing accounts, generating reports, and configuring settings.\n\n" .
            "**Transparency:** I am a rule-based assistant. Every number I give you is queried live from your ICOTAS database — nothing is invented.",
            'help',
            [],
            ['Average rating', 'Instructors needing attention', 'How do I create a survey?', 'How do I open a QR session?', 'Open analytics']
        );
    }

    private function thanks(): array
    {
        return $this->wrap('You are always welcome! Ask me anything about your evaluation data anytime.', 'thanks');
    }

    private function fallback(string $message): array
    {
        return $this->wrap(
            "I did not fully understand that. I am best at questions about your **evaluation data** (ratings, participation, sessions, instructors, themes) and **system how-tos**.\n\n" .
            "Try one of the suggestions below, or type **help** to see everything I can do.",
            'unknown',
            [],
            ['Help', 'Average rating', 'Open QR sessions', 'Instructors needing attention']
        );
    }

    /* ---------------- Data-backed intents ---------------- */

    private function scopeWhere(string $column = 'i.department_id'): string
    {
        return $this->deptId !== null ? " AND {$column} = " . (int) $this->deptId : '';
    }

    private function scopeParams(): array
    {
        return $this->deptId !== null ? [$this->deptId] : [];
    }

    private function scopeLabel(): string
    {
        if ($this->deptId === null) {
            return 'institution-wide';
        }
        $name = Database::scalar('SELECT name FROM departments WHERE id = ?', [$this->deptId]);
        return $name ? (string) $name : 'your department';
    }

    private function averageRating(): array
    {
        $scope = $this->demo ? 1 : 0;
        $row = Database::fetch(
            'SELECT COUNT(ra.id) AS rating_count, ROUND(AVG(ra.numeric_value), 2) AS average
             FROM response_answers ra
             JOIN evaluation_responses r ON r.id = ra.response_id
             JOIN evaluation_sessions es ON es.id = r.evaluation_session_id
             JOIN evaluation_assignments a ON a.id = es.assignment_id
             JOIN users i ON i.id = a.instructor_id
             WHERE es.is_demo = ? AND es.status IN ("active","expired","closed")
               AND ra.numeric_value IS NOT NULL' . $this->scopeWhere(),
            array_merge([$scope], $this->scopeParams())
        );
        $avg = $row['average'] !== null ? (float) $row['average'] : null;
        $count = (int) ($row['rating_count'] ?? 0);

        if ($avg === null) {
            return $this->wrap("There are **no submitted ratings yet** in the {$this->scopeLabel()} scope, so I cannot compute an average. Once students submit evaluations through a QR session, I can report the average here.", 'average_rating',
                [['label' => 'Open QR Sessions', 'url' => url('dean/sessions')]],
                ['How do I open a QR session?', 'Participation rate']);
        }

        $tone = $avg >= 4.5 ? 'excellent' : ($avg >= 3.5 ? 'good' : ($avg >= 2.5 ? 'fair' : 'poor'));
        $interpretation = [
            'excellent' => 'Very Satisfactory range (4.50–5.00).',
            'good'      => 'Satisfactory range (3.50–4.49).',
            'fair'      => 'Fair range (2.50–3.49) — worth a closer look.',
            'poor'      => 'Needs Attention range (below 2.50) — consider immediate follow-up.',
        ][$tone];

        $cats = Database::fetchAll(
            'SELECT q.category, ROUND(AVG(ra.numeric_value), 2) AS average
             FROM response_answers ra
             JOIN survey_questions q ON q.id = ra.question_id
             JOIN evaluation_responses r ON r.id = ra.response_id
             JOIN evaluation_sessions es ON es.id = r.evaluation_session_id
             JOIN evaluation_assignments a ON a.id = es.assignment_id
             JOIN users i ON i.id = a.instructor_id
             WHERE es.is_demo = ? AND es.status IN ("active","expired","closed")
               AND ra.numeric_value IS NOT NULL' . $this->scopeWhere() . '
             GROUP BY q.category ORDER BY average ASC LIMIT 3',
            array_merge([$scope], $this->scopeParams())
        );
        $catLines = '';
        if ($cats) {
            $catLines = "\n\n**Lowest-rated categories:**";
            foreach ($cats as $c) {
                $catLines .= "\n- {$c['category']} — {$c['average']}";
            }
        }

        return $this->wrap(
            "**Overall average rating: {$avg} / 5.00** based on " . number_format($count) . " individual ratings in the {$this->scopeLabel()} scope.\n\n" .
            "Interpretation: **{$interpretation}**" . $catLines,
            'average_rating',
            [['label' => 'Open Teaching Analytics', 'url' => url('dean/analytics')], ['label' => 'AI Insights', 'url' => url('dean/ai-insights')]],
            ['Which instructors need attention?', 'Sentiment breakdown', 'Common feedback themes']
        );
    }

    private function atRisk(): array
    {
        $scope = $this->demo ? 1 : 0;
        $threshold = max(3, Setting::privacyThreshold());
        $rows = Database::fetchAll(
            'SELECT i.id, i.first_name, i.last_name, ROUND(AVG(ra.numeric_value), 2) AS average,
                    COUNT(DISTINCT r.id) AS response_count
             FROM evaluation_sessions es
             JOIN evaluation_assignments a ON a.id = es.assignment_id
             JOIN users i ON i.id = a.instructor_id
             JOIN evaluation_responses r ON r.evaluation_session_id = es.id
             JOIN response_answers ra ON ra.response_id = r.id AND ra.numeric_value IS NOT NULL
             WHERE es.is_demo = ? AND es.status IN ("active","expired","closed")' . $this->scopeWhere() . '
             GROUP BY i.id, i.first_name, i.last_name
             HAVING COUNT(DISTINCT r.id) >= ? AND AVG(ra.numeric_value) < 3.60
             ORDER BY average ASC LIMIT 5',
            array_merge([$scope], $this->scopeParams(), [$threshold])
        );

        if (!$rows) {
            return $this->wrap(
                "**Good news — no instructor is currently flagged.** With at least {$threshold} responses each, nobody in the {$this->scopeLabel()} scope is averaging below 3.60.",
                'at_risk',
                [['label' => 'Open Predictive Analytics', 'url' => url('dean/predictions')]],
                ['Top performing instructors', 'Prediction trends']
            );
        }

        $lines = "";
        foreach ($rows as $r) {
            $name = trim($r['first_name'] . ' ' . $r['last_name']);
            $lines .= "\n- **{$name}** — average {$r['average']} from {$r['response_count']} response(s)";
        }
        return $this->wrap(
            "**Instructors who may need support** (average below 3.60 with at least {$threshold} responses) in the {$this->scopeLabel()} scope:{$lines}\n\n" .
            "Remember: ratings are one signal. Pair them with class observations and a conversation before any personnel decision.",
            'at_risk',
            [['label' => 'Open Recommendations', 'url' => url('dean/recommendations')], ['label' => 'Predictive Analytics', 'url' => url('dean/predictions')]],
            ['Recommendations for them', 'Prediction trends', 'Top performing instructors']
        );
    }

    private function topInstructors(): array
    {
        $scope = $this->demo ? 1 : 0;
        $rows = Database::fetchAll(
            'SELECT i.first_name, i.last_name, ROUND(AVG(ra.numeric_value), 2) AS average,
                    COUNT(DISTINCT r.id) AS response_count
             FROM evaluation_sessions es
             JOIN evaluation_assignments a ON a.id = es.assignment_id
             JOIN users i ON i.id = a.instructor_id
             JOIN evaluation_responses r ON r.evaluation_session_id = es.id
             JOIN response_answers ra ON ra.response_id = r.id AND ra.numeric_value IS NOT NULL
             WHERE es.is_demo = ? AND es.status IN ("active","expired","closed")' . $this->scopeWhere() . '
             GROUP BY i.id, i.first_name, i.last_name
             HAVING COUNT(DISTINCT r.id) >= 3
             ORDER BY average DESC LIMIT 5',
            array_merge([$scope], $this->scopeParams())
        );
        if (!$rows) {
            return $this->wrap("Not enough evaluated responses yet to rank instructors in the {$this->scopeLabel()} scope. Check again after more QR sessions close.", 'top_instructors',
                [['label' => 'Open QR Sessions', 'url' => url('dean/sessions')]],
                ['Average rating', 'Participation rate']);
        }
        $lines = "";
        foreach ($rows as $n => $r) {
            $medal = ['🥇', '🥈', '🥉'][$n] ?? '•';
            $name = trim($r['first_name'] . ' ' . $r['last_name']);
            $lines .= "\n- {$medal} **{$name}** — {$r['average']} ({$r['response_count']} responses)";
        }
        return $this->wrap("**Top-rated instructors** in the {$this->scopeLabel()} scope:{$lines}", 'top_instructors',
            [['label' => 'Open Teaching Analytics', 'url' => url('dean/analytics')]],
            ['Instructors needing attention', 'Average rating']);
    }

    private function openSessions(): array
    {
        $scope = $this->demo ? 1 : 0;
        $rows = Database::fetchAll(
            'SELECT es.session_code, es.opens_at, es.expires_at, es.status, a.title,
                    i.first_name, i.last_name, c.code AS course_code,
                    (SELECT COUNT(*) FROM evaluation_participation ep WHERE ep.evaluation_session_id = es.id AND ep.status = "submitted") AS submitted,
                    (SELECT COUNT(*) FROM evaluation_eligibility_tokens t WHERE t.evaluation_session_id = es.id) AS eligible
             FROM evaluation_sessions es
             JOIN evaluation_assignments a ON a.id = es.assignment_id
             JOIN users i ON i.id = a.instructor_id
             JOIN courses c ON c.id = a.course_id
             WHERE es.is_demo = ? AND es.status = "active"
               AND NOW() BETWEEN es.opens_at AND es.expires_at' . $this->scopeWhere() . '
             ORDER BY es.expires_at ASC LIMIT 6',
            array_merge([$scope], $this->scopeParams())
        );

        if (!$rows) {
            return $this->wrap("There are **no QR sessions currently open** in the {$this->scopeLabel()} scope. Open one from QR Sessions → Open QR Session and share the code or poster with your class.", 'open_sessions',
                [['label' => 'Open QR Sessions page', 'url' => url('dean/sessions')], ['label' => 'Create a session', 'url' => url('dean/sessions/create')]],
                ['How do I open a QR session?', 'Participation rate']);
        }

        $lines = "";
        foreach ($rows as $r) {
            $name = trim($r['first_name'] . ' ' . $r['last_name']);
            $ends = date('M j, g:i A', strtotime((string) $r['expires_at']));
            $lines .= "\n- **{$r['session_code']}** · " . e($r['title']) . " ({$r['course_code']}, {$name}) — {$r['submitted']}/{$r['eligible']} submitted, closes {$ends}";
        }
        return $this->wrap("**" . count($rows) . " QR session(s) are open** in the {$this->scopeLabel()} scope:{$lines}", 'open_sessions',
            [['label' => 'Open QR Sessions page', 'url' => url('dean/sessions')]],
            ['Participation rate', 'Pending students', 'How do I open a QR session?']);
    }

    private function participation(): array
    {
        $scope = $this->demo ? 1 : 0;
        $row = Database::fetch(
            'SELECT
                (SELECT COUNT(*) FROM evaluation_eligibility_tokens t
                   JOIN evaluation_sessions es ON es.id = t.evaluation_session_id
                   JOIN evaluation_assignments a ON a.id = es.assignment_id
                   JOIN users i ON i.id = a.instructor_id
                   WHERE es.is_demo = ? AND es.status IN ("active","expired","closed")' . $this->scopeWhere() . ') AS eligible,
                (SELECT COUNT(*) FROM evaluation_participation ep
                   JOIN evaluation_sessions es ON es.id = ep.evaluation_session_id
                   JOIN evaluation_assignments a ON a.id = es.assignment_id
                   JOIN users i ON i.id = a.instructor_id
                   WHERE es.is_demo = ? AND es.status IN ("active","expired","closed") AND ep.status = "submitted"' . $this->scopeWhere() . ') AS submitted',
            array_merge([$scope], $this->scopeParams(), [$scope], $this->scopeParams())
        );
        $eligible = (int) ($row['eligible'] ?? 0);
        $submitted = (int) ($row['submitted'] ?? 0);
        if ($eligible === 0) {
            return $this->wrap("No eligible evaluation slots exist yet in the {$this->scopeLabel()} scope. Create an evaluation assignment and open a QR session to start collecting responses.", 'participation',
                [['label' => 'Create an assignment', 'url' => url('dean/assignments/create')]],
                ['How do I open a QR session?', 'Average rating']);
        }
        $rate = round($submitted / $eligible * 100, 1);
        $tone = $rate >= 75 ? 'Excellent turnout!' : ($rate >= 50 ? 'A decent turnout — a reminder to classes usually lifts this.' : 'Turnout is low. Consider re-sharing the QR poster or extending the session window.');
        return $this->wrap(
            "**Participation rate: {$rate}%** — {$submitted} of " . number_format($eligible) . " eligible students have submitted in the {$this->scopeLabel()} scope.\n\n{$tone}",
            'participation',
            [['label' => 'Open Teaching Analytics', 'url' => url('dean/analytics')], ['label' => 'QR Sessions', 'url' => url('dean/sessions')]],
            ['Pending students', 'Open QR sessions', 'Average rating']
        );
    }

    private function sentiment(): array
    {
        $scope = $this->demo ? 1 : 0;
        $rows = Database::fetchAll(
            'SELECT sr.sentiment_label AS label, COUNT(*) AS count
             FROM sentiment_results sr
             JOIN evaluation_responses r ON r.id = sr.response_id
             JOIN evaluation_sessions es ON es.id = r.evaluation_session_id
             JOIN evaluation_assignments a ON a.id = es.assignment_id
             JOIN users i ON i.id = a.instructor_id
             WHERE es.is_demo = ? AND es.status IN ("active","expired","closed")' . $this->scopeWhere() . '
             GROUP BY sr.sentiment_label',
            array_merge([$scope], $this->scopeParams())
        );
        $map = ['positive' => 0, 'neutral' => 0, 'negative' => 0, 'mixed' => 0];
        $total = 0;
        foreach ($rows as $r) {
            $map[$r['label']] = (int) $r['count'];
            $total += (int) $r['count'];
        }
        if ($total === 0) {
            return $this->wrap("No written comments have been analyzed yet in the {$this->scopeLabel()} scope. Sentiment appears once students submit text feedback through an evaluation.", 'sentiment',
                [['label' => 'AI Insights', 'url' => url('dean/ai-insights')]],
                ['Common feedback themes', 'Average rating']);
        }
        $pct = static fn (int $n): string => round($n / $total * 100, 1) . '%';
        return $this->wrap(
            "**Sentiment across {$total} analyzed comment(s)** ({$this->scopeLabel()}):\n" .
            "- 🟢 Positive — {$map['positive']} ({$pct($map['positive'])})\n" .
            "- ⚪ Neutral — {$map['neutral']} ({$pct($map['neutral'])})\n" .
            "- 🔴 Negative — {$map['negative']} ({$pct($map['negative'])})\n" .
            "- 🟡 Mixed — {$map['mixed']} ({$pct($map['mixed'])})\n\n" .
            "This comes from the rule-based sentiment engine; treat it as a signal, not a verdict.",
            'sentiment',
            [['label' => 'Open AI Insights', 'url' => url('dean/ai-insights')]],
            ['Common feedback themes', 'Average rating']
        );
    }

    private function themes(): array
    {
        $scope = $this->demo ? 1 : 0;
        $rows = Database::fetchAll(
            'SELECT ft.theme, COUNT(DISTINCT ft.response_id) AS count
             FROM feedback_themes ft
             JOIN evaluation_responses r ON r.id = ft.response_id
             JOIN evaluation_sessions es ON es.id = r.evaluation_session_id
             JOIN evaluation_assignments a ON a.id = es.assignment_id
             JOIN users i ON i.id = a.instructor_id
             WHERE es.is_demo = ? AND es.status IN ("active","expired","closed")' . $this->scopeWhere() . '
             GROUP BY ft.theme ORDER BY count DESC LIMIT 6',
            array_merge([$scope], $this->scopeParams())
        );
        if (!$rows) {
            return $this->wrap("No feedback themes have been detected yet in the {$this->scopeLabel()} scope. Themes are extracted from written comments once evaluations come in.", 'themes',
                [['label' => 'AI Insights', 'url' => url('dean/ai-insights')]],
                ['Sentiment breakdown', 'Average rating']);
        }
        $lines = "";
        foreach ($rows as $r) {
            $lines .= "\n- **{$r['theme']}** — {$r['count']} mention(s)";
        }
        return $this->wrap("**Most common feedback themes** ({$this->scopeLabel()}):{$lines}", 'themes',
            [['label' => 'Open AI Insights', 'url' => url('dean/ai-insights')]],
            ['Recommendations', 'Sentiment breakdown']);
    }

    private function recommendations(): array
    {
        $scope = $this->demo ? 1 : 0;
        $rows = Database::fetchAll(
            'SELECT ir.theme, ir.concern, ir.recommendation, ir.priority, i.first_name, i.last_name
             FROM instructor_recommendations ir
             JOIN users i ON i.id = ir.instructor_id
             WHERE i.is_demo = ? AND ir.status IN ("open","acknowledged","in_progress")' . $this->scopeWhere('i.department_id') . '
             ORDER BY FIELD(ir.priority, "high","medium","low"), ir.updated_at DESC LIMIT 4',
            array_merge([$scope], $this->scopeParams())
        );
        $open = (int) Database::scalar(
            'SELECT COUNT(*) FROM instructor_recommendations ir JOIN users i ON i.id = ir.instructor_id
             WHERE i.is_demo = ? AND ir.status IN ("open","acknowledged","in_progress")' . $this->scopeWhere('i.department_id'),
            array_merge([$scope], $this->scopeParams()),
            0
        );
        if (!$rows) {
            return $this->wrap("There are **no open recommendations** right now in the {$this->scopeLabel()} scope. Generate indicators from the Predictive Analytics page to create new ones.", 'recommendations',
                [['label' => 'Open Recommendations', 'url' => url('dean/recommendations')], ['label' => 'Generate predictions', 'url' => url('dean/predictions')]],
                ['Prediction trends', 'Instructors needing attention']);
        }
        $lines = "";
        foreach ($rows as $r) {
            $name = trim($r['first_name'] . ' ' . $r['last_name']);
            $lines .= "\n- **{$r['theme']}** ({$r['priority']}) for {$name} — {$r['recommendation']}";
        }
        return $this->wrap("There are **{$open} open recommendation(s)**. Top items ({$this->scopeLabel()}):{$lines}", 'recommendations',
            [['label' => 'Open Recommendations', 'url' => url('dean/recommendations')]],
            ['Instructors needing attention', 'Prediction trends']);
    }

    private function predictions(): array
    {
        $scope = $this->demo ? 1 : 0;
        $rows = Database::fetchAll(
            'SELECT pr.risk_level, pr.current_average, pr.forecast_average, pr.slope, i.first_name, i.last_name
             FROM prediction_results pr
             JOIN users i ON i.id = pr.instructor_id
             WHERE i.is_demo = ?
               AND pr.id = (SELECT MAX(p2.id) FROM prediction_results p2 WHERE p2.instructor_id = pr.instructor_id)' .
            ($this->deptId !== null ? ' AND i.department_id = ' . (int) $this->deptId : '') . '
             ORDER BY FIELD(pr.risk_level, "needs_attention","improving","stable","insufficient_data") LIMIT 5',
            array_merge([$scope], $this->scopeParams())
        );
        $counts = ['needs_attention' => 0, 'improving' => 0, 'stable' => 0, 'insufficient_data' => 0];
        foreach ($rows as $r) {
            $counts[$r['risk_level']] = ($counts[$r['risk_level']] ?? 0) + 1;
        }
        $flagged = array_values(array_filter($rows, static fn ($r) => $r['risk_level'] === 'needs_attention'));
        $lines = "";
        foreach (array_slice($flagged, 0, 3) as $r) {
            $name = trim($r['first_name'] . ' ' . $r['last_name']);
            $lines .= "\n- **{$name}** — now {$r['current_average']}, forecast {$r['forecast_average']} (slope {$r['slope']})";
        }
        return $this->wrap(
            "**Latest trend indicators** ({$this->scopeLabel()}): " .
            "{$counts['needs_attention']} needs attention · {$counts['improving']} improving · {$counts['stable']} stable · {$counts['insufficient_data']} insufficient data." .
            ($lines !== '' ? "\n\n**Flagged for attention:**{$lines}" : '') .
            "\n\nThese are rule-based estimates, not validated forecasts — pair them with human judgment.",
            'predictions',
            [['label' => 'Open Predictive Analytics', 'url' => url('dean/predictions')]],
            ['Instructors needing attention', 'Recommendations']
        );
    }

    private function pending(): array
    {
        $scope = $this->demo ? 1 : 0;
        $row = Database::fetch(
            'SELECT COUNT(*) AS pending
             FROM evaluation_participation ep
             JOIN evaluation_sessions es ON es.id = ep.evaluation_session_id
             JOIN evaluation_assignments a ON a.id = es.assignment_id
             JOIN users i ON i.id = a.instructor_id
             WHERE es.is_demo = ? AND es.status = "active"
               AND NOW() BETWEEN es.opens_at AND es.expires_at
               AND ep.status = "pending"' . $this->scopeWhere(),
            array_merge([$scope], $this->scopeParams())
        );
        $pending = (int) ($row['pending'] ?? 0);
        if ($pending === 0) {
            return $this->wrap("**No pending students** right now — every eligible student in currently-open sessions has either submitted, or there are no open sessions in the {$this->scopeLabel()} scope.", 'pending_students',
                [['label' => 'Open QR Sessions', 'url' => url('dean/sessions')]],
                ['Open QR sessions', 'Participation rate']);
        }
        return $this->wrap("**{$pending} eligible student submission(s) are still pending** in open sessions ({$this->scopeLabel()}). Because responses are anonymous, ICOTAS shows counts only — never who has or has not submitted.", 'pending_students',
            [['label' => 'Open QR Sessions', 'url' => url('dean/sessions')]],
            ['Participation rate', 'Open QR sessions']);
    }

    private function countRole(string $role): array
    {
        $count = (int) Database::scalar(
            'SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id
             WHERE r.slug = ? AND u.is_demo = ?' . ($this->deptId !== null ? ' AND u.department_id = ' . (int) $this->deptId : ''),
            [$role, $this->demo ? 1 : 0],
            0
        );
        $label = $role === 'instructor' ? 'instructor' : 'student';
        $page = $role === 'instructor' ? 'dean/users?role=instructor' : 'dean/users?role=student';
        return $this->wrap("There are **" . number_format($count) . " active {$label} account(s)** in the {$this->scopeLabel()} scope.", 'count_' . $role,
            [['label' => 'Open User Management', 'url' => url('dean/users')], ['label' => 'Add an account', 'url' => url('dean/users/create')]],
            ['How do I add a user?', 'Participation rate']);
    }

    private function reports(): array
    {
        return $this->wrap(
            "**Generating reports:**\n" .
            "1. Open **Reports** and pick a report type (faculty summary, individual instructor, department, participation, sentiment, predictive, executive).\n" .
            "2. Set filters (academic year, semester, department, instructor, date range).\n" .
            "3. Choose **CSV** for spreadsheets, **PDF** for print-ready copies, or **HTML** for the browser view.\n\n" .
            "Every export is branded, timestamped, and recorded in report history. Instructor-facing exports never contain student-identifying data.",
            'reports',
            [['label' => 'Open Reports', 'url' => url('dean/reports')]],
            ['Participation rate', 'Average rating']
        );
    }

    private function surveyHelp(): array
    {
        return $this->wrap(
            "**Creating an evaluation questionnaire:**\n" .
            "1. Open **Survey Builder → New Survey** and give it a title and category.\n" .
            "2. Add questions — Likert 1–5, agreement, numeric, single/multiple choice, yes/no, short or long text.\n" .
            "3. Drag the ⋮⋮ handle to reorder; toggle **Required** per question.\n" .
            "4. Click **Publish** — published versions are immutable. Editing creates a new draft version, so historical responses always map to the exact instrument used.\n\n" .
            "**Tip:** start from **Survey Templates** — the seven institutional instruments (Teaching Effectiveness, Classroom Communication, etc.) clone in one click.",
            'survey_help',
            [['label' => 'Open Survey Builder', 'url' => url('dean/surveys')], ['label' => 'Browse templates', 'url' => url('dean/surveys/templates')]],
            ['How do I open a QR session?', 'How do I create an assignment?']
        );
    }

    private function sessionHelp(): array
    {
        return $this->wrap(
            "**Running a QR evaluation session:**\n" .
            "1. First create an **Evaluation Assignment** (survey version + instructor + course + section + period).\n" .
            "2. Go to **QR Sessions → Open QR Session**, pick the assignment, and set the opening and expiry times.\n" .
            "3. ICOTAS generates a secure session code and QR poster; eligible students are enrolled automatically from the roster.\n" .
            "4. Students scan with their phone camera (or type the session code) and submit once — duplicates are blocked by design and responses are anonymous.\n" .
            "5. Monitor submissions live on the session page; close or revoke anytime.",
            'session_help',
            [['label' => 'Open QR Sessions', 'url' => url('dean/sessions')], ['label' => 'New assignment', 'url' => url('dean/assignments/create')]],
            ['Participation rate', 'How do I create an assignment?', 'Open QR sessions']
        );
    }

    private function userHelp(): array
    {
        return $this->wrap(
            "**Managing accounts:**\n" .
            "- **Create one:** Users → New user. Choose the role; instructors get a generated temporary password that must be changed at first sign-in.\n" .
            "- **Bulk create:** Users → Import CSV — download the template first; the importer validates every row and reports skipped ones.\n" .
            "- **Administrator accounts:** Users → Administrators (Dean-only) — create Dean/Academic Head accounts directly, no invite codes.\n" .
            "- **Reset password:** open the account → Reset password. This signs the person out everywhere and forces a new password at next sign-in.\n" .
            "- **Deactivate:** toggle status instead of deleting, so historical evaluation records stay intact."
            . ($this->deptId !== null ? "\n\nYou are department-scoped, so accounts you manage belong to your department." : ''),
            'user_help',
            [['label' => 'Open User Management', 'url' => url('dean/users')], ['label' => 'New user', 'url' => url('dean/users/create')]],
            ['How do I enroll students?', 'My account info']
        );
    }

    private function academicHelp(): array
    {
        return $this->wrap(
            "**Academic structure** lives under **Academic Structure** in the sidebar:\n" .
            "- **Departments → Programs → Courses → Sections** — the organizational hierarchy.\n" .
            "- **Academic Years & Semesters** — mark one as *current* to drive default filters.\n" .
            "- **Schedules** — class timetables linked to instructors and sections.\n" .
            "- **Teaching Loads** — which instructor handles which course/section per period.\n" .
            "- **Enrollments** — the student roster per course/section/period; this is what makes students eligible for QR sessions.\n\n" .
            "Order matters: department → program → course/section → year/semester → schedule/load → enrollment.",
            'academic_help',
            [['label' => 'Open Departments', 'url' => url('dean/academic/departments')], ['label' => 'Open Enrollments', 'url' => url('dean/academic/enrollments')]],
            ['How do I add a user?', 'How do I open a QR session?']
        );
    }

    private function demoHelp(): array
    {
        $isAdmin = Auth::isAdmin();
        if (!$isAdmin) {
            return $this->wrap('Demonstration data management is available to Deans and Academic Heads.', 'demo_help');
        }
        return $this->wrap(
            "**Demonstration data** is fictional, flagged `is_demo`, and fully isolated from live records:\n" .
            "- **Generate** — seeds departments, users, sessions, and 700+ synthetic responses, and switches demo mode on.\n" .
            "- **Reset** — deletes every `is_demo` record and turns demo mode off. Live records are never touched.\n\n" .
            "While demo mode is ON, student self-registration is closed and every screen is badged so nobody mistakes synthetic data for real results.",
            'demo_help',
            [['label' => 'Open Demo Data', 'url' => url('dean/demo')]],
            ['Settings overview', 'Average rating']
        );
    }

    private function settingsHelp(): array
    {
        return $this->wrap(
            "**System settings** you can tune (Settings page):\n" .
            "- **Privacy:** minimum responses before anonymized comments are shown; comments on/off.\n" .
            "- **Prediction:** minimum responses/periods, trend window, improving/declining slope thresholds, negative-comment ratio.\n" .
            "- **Evaluation access:** student self-scan, student sign-up, default QR session length.\n" .
            "- **Identity:** institution name, system name, tagline, current academic year and semester.\n\n" .
            "Thresholds change future calculations immediately; stored prediction results keep the threshold snapshot they were generated with, for transparency.",
            'settings_help',
            [['label' => 'Open Settings', 'url' => url('dean/settings')]],
            ['Demo data', 'Average rating']
        );
    }

    private function myProfile(): array
    {
        $user = Auth::user();
        $dept = $this->deptId !== null
            ? (string) (Database::scalar('SELECT name FROM departments WHERE id = ?', [$this->deptId]) ?? 'Unknown')
            : 'Institution-wide (unscoped)';
        return $this->wrap(
            "**Your account:**\n" .
            "- Name: **" . full_name($user) . "**\n" .
            "- Role: **" . ($user['role_name'] ?? Auth::role()) . "**\n" .
            "- Email: " . ($user['email'] ?? '—') . "\n" .
            "- Data scope: **{$dept}**\n" .
            "- Last sign-in: " . format_datetime($user['last_login_at'] ?? null),
            'my_profile',
            [['label' => 'Change password', 'url' => url('account/password')]],
            ['Help', 'Average rating']
        );
    }

    private function audit(): array
    {
        $rows = Database::fetchAll(
            'SELECT a.action, a.description, a.created_at, u.first_name, u.last_name
             FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id' .
            ($this->deptId !== null ? ' WHERE u.department_id = ' . (int) $this->deptId : '') . '
             ORDER BY a.created_at DESC LIMIT 5'
        );
        if (!$rows) {
            return $this->wrap('No audit events recorded yet for your scope.', 'audit',
                [['label' => 'Open Audit Logs', 'url' => url('dean/audit-logs')]],
                ['Notifications', 'Help']);
        }
        $lines = "";
        foreach ($rows as $r) {
            $who = trim(($r['first_name'] ?? 'System') . ' ' . ($r['last_name'] ?? ''));
            $when = date('M j, g:i A', strtotime((string) $r['created_at']));
            $desc = str_limit((string) ($r['description'] ?? $r['action']), 90);
            $lines .= "\n- **{$r['action']}** — {$desc} ({$who}, {$when})";
        }
        return $this->wrap("**Recent activity** in your scope:{$lines}", 'audit',
            [['label' => 'Open Audit Logs', 'url' => url('dean/audit-logs')]],
            ['Notifications', 'Help']);
    }

    private function notifications(): array
    {
        $unread = (int) Database::scalar(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0',
            [Auth::id()],
            0
        );
        $rows = Database::fetchAll(
            'SELECT title, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 3',
            [Auth::id()]
        );
        $lines = "";
        foreach ($rows as $r) {
            $lines .= "\n- " . str_limit((string) $r['title'], 80) . " — " . date('M j', strtotime((string) $r['created_at']));
        }
        return $this->wrap(
            "You have **{$unread} unread notification(s)**." . ($lines !== '' ? "\n\nLatest:{$lines}" : ''),
            'notifications',
            [['label' => 'Open Notifications', 'url' => url('notifications')]],
            ['Help', 'Open QR sessions']
        );
    }

    /* ---------------- Navigation ---------------- */

    private function navigate(string $target): array
    {
        $map = [
            'dashboard'       => ['Institutional Dashboard', 'dean/dashboard', 'bi-speedometer2'],
            'analytics'       => ['Teaching Analytics', 'dean/analytics', 'bi-graph-up-arrow'],
            'ai'              => ['AI-Assisted Insights', 'dean/ai-insights', 'bi-stars'],
            'predictions'     => ['Predictive Analytics', 'dean/predictions', 'bi-activity'],
            'recommendations' => ['Recommendations', 'dean/recommendations', 'bi-lightbulb'],
            'surveys'         => ['Survey Builder', 'dean/surveys', 'bi-ui-checks'],
            'assignments'     => ['Evaluation Assignments', 'dean/assignments', 'bi-clipboard-check'],
            'sessions'        => ['QR Sessions', 'dean/sessions', 'bi-qr-code'],
            'observations'    => ['Class Observations', 'dean/observations', 'bi-eye'],
            'uat'             => ['UAT Module', 'dean/uat', 'bi-patch-check'],
            'users'           => ['User Management', 'dean/users', 'bi-people'],
            'administrators'  => ['Administrator Accounts', 'dean/administrators', 'bi-shield-lock'],
            'departments'     => ['Departments', 'dean/academic/departments', 'bi-building'],
            'programs'        => ['Programs', 'dean/academic/programs', 'bi-diagram-3'],
            'courses'         => ['Courses', 'dean/academic/courses', 'bi-journal-bookmark'],
            'sections'        => ['Sections', 'dean/academic/sections', 'bi-people-fill'],
            'schedules'       => ['Class Schedules', 'dean/academic/schedules', 'bi-clock-history'],
            'enrollments'     => ['Student Enrollments', 'dean/academic/enrollments', 'bi-person-check'],
            'reports'         => ['Reports', 'dean/reports', 'bi-file-earmark-text'],
            'audit'           => ['Audit Logs', 'dean/audit-logs', 'bi-shield-check'],
            'settings'        => ['System Settings', 'dean/settings', 'bi-gear'],
            'demo'            => ['Demonstration Data', 'dean/demo', 'bi-database-gear'],
            'notifications'   => ['Notifications', 'notifications', 'bi-bell'],
        ];
        if (!isset($map[$target])) {
            return $this->fallback($target);
        }
        [$label, $path, $icon] = $map[$target];
        if ($target === 'administrators' && !Auth::isDean()) {
            return $this->wrap('The Administrator Accounts module is restricted to Deans.', 'nav_denied');
        }
        return $this->wrap(
            "Opening **{$label}** for you — tap the button or the link below.",
            'nav_' . $target,
            [['label' => $label, 'url' => url($path)]],
            ['Help', 'Average rating']
        );
    }

    /* ---------------- Response plumbing ---------------- */

    private function wrap(string $text, string $intent, array $actions = [], array $chips = []): array
    {
        return [
            'text'    => $text,
            'actions' => $actions,
            'chips'   => $chips,
            'intent'  => $intent,
        ];
    }

    /**
     * Suggested starter prompts for an empty conversation.
     */
    public function starters(): array
    {
        return [
            ['icon' => 'bi-speedometer2',   'title' => 'Average rating',          'sub' => 'Overall score across evaluated sessions', 'prompt' => 'What is the average rating?'],
            ['icon' => 'bi-exclamation-triangle', 'title' => 'Needs attention',   'sub' => 'Instructors falling below threshold', 'prompt' => 'Which instructors need attention?'],
            ['icon' => 'bi-qr-code',        'title' => 'Open QR sessions',        'sub' => 'Live sessions and submission counts', 'prompt' => 'Show open QR sessions'],
            ['icon' => 'bi-people',         'title' => 'Participation rate',      'sub' => 'Submitted vs eligible students', 'prompt' => 'What is the participation rate?'],
            ['icon' => 'bi-emoji-smile',    'title' => 'Sentiment breakdown',     'sub' => 'How students feel in comments', 'prompt' => 'Show the sentiment breakdown'],
            ['icon' => 'bi-tags',           'title' => 'Feedback themes',         'sub' => 'Most common topics raised', 'prompt' => 'What are the common feedback themes?'],
            ['icon' => 'bi-trophy',         'title' => 'Top performers',          'sub' => 'Highest-rated instructors', 'prompt' => 'Who are the top instructors?'],
            ['icon' => 'bi-lightbulb',      'title' => 'Recommendations',         'sub' => 'Open coaching suggestions', 'prompt' => 'Show recommendations'],
        ];
    }
}
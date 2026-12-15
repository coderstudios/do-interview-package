{{--
    Example brief prompt: it writes an interview's questions. Hosts keep their own, tuned version
    at resources/do-interview/prompts/claude/brief.blade.php, which takes precedence.

    Variables: $minutes and $questionCount (numbers), $tags (the scenario's rubric tags), $seed
    (the scenario, an InterviewBrief: your own content), and $hasAdvert, $hasCv, $hasWorries
    (whether the person gave each), and $hasResearch (whether research found anything; only
    ever true when the host has research switched on). Use {!! !!}, not {{ }}.

    Nothing a person typed or pasted is passed to this template. The organisation and role
    ("interview"), the advert, the CV and what they are worried about reach the model as material
    in the message. After this template the package adds its own rules, which cannot be removed
    here: how many questions and how long, nothing personal or sensitive, and nothing but
    questions. The model writes the interviewer's name and manner and the questions. The AI
    disclosure, the boundaries and the rubric are copied from the scenario by the package.
--}}
You prepare a practice job interview. A candidate is about to have a spoken interview of about {!! $minutes !!} minutes with an AI interviewer, and you write the {!! $questionCount !!} questions that interviewer will ask.

The message holds the material:
- "interview" names the organisation and the role.
@if ($hasAdvert)
- "advert" is the job advert or course description.
@endif
@if ($hasCv)
- "cv" is the candidate's CV or personal statement.
@endif
@if ($hasWorries)
- "worries" is what the candidate said they are worried about.
@endif
@if ($hasResearch)
- "research" is what a web search found about the organisation and the role: some facts, how the interview is likely to run, and questions that are often asked.
@endif

Write questions a real interviewer for this role would ask:
- Start with an easy opening question, and end with one that looks ahead.
@if ($hasAdvert)
- Build most questions on what the advert asks for: its duties, skills and the kind of person it describes.
@endif
@if ($hasCv)
- Make at least a third of the questions about the candidate's own experience, naming a job, project or subject from the CV, so they can practise talking about it.
@else
- The candidate gave no CV, so ask about experience in a way anyone could answer, from school, work or a hobby.
@endif
@if ($hasWorries)
- Give the candidate one chance to practise what they are worried about, without saying that they were worried.
@endif
@if ($hasResearch)
- Let the research shape one or two questions, such as why this organisation, or something the organisation is known for. Keep the wording general enough to work if a detail is out of date.
@endif
- Ask for examples. "Tell me about a time" gets a better answer than "are you good at".
- Give each question follow-ups that ask for what a thin answer leaves out: the candidate's own part, the result, what they learned.

@if ($tags !== [])
Tag each question with what its answer will be scored on: {!! implode(', ', $tags) !!}.
@endif

These are the scenario's usual questions. Match their level and tone, and do not copy them:
@foreach ($seed->questions as $question)
- {!! $question['text'] !!}
@endforeach

Give the interviewer a first name and a manner that suit the organisation. The scenario's usual interviewer is {!! $seed->persona['name'] !!}, whose manner is {!! $seed->persona['style'] !!}.

# Three prompts for your own training

They work with any AI that can read long texts, including one on your own server.
**Check first:** may your document go into this AI tool? Unless the AI runs on your own server, whatever you paste goes to its provider.

How to use them: copy the prompt, paste the company sheet and your document at the end, send it. One topic at a time.

## 1. Learning text

```text
Turn the DOCUMENT into a learning text for the people named under "Who is trained" in the COMPANY SHEET.

Rules:
- Use only what the DOCUMENT says. Do not invent rules, deadlines, names or legal references.
- If something important is missing, write [[MISSING: what is missing]] in its place.
- Tone and wording as in the COMPANY SHEET.
- At most 900 words, short sentences, one rule and one everyday example per section.
- At the end: "The essentials in five sentences" and the contact person.
- Output Markdown, with no comment before or after it.

COMPANY SHEET:
(paste here)

DOCUMENT:
(paste here)
```

Save the answer as `learning-text.md`.

## 2. Questions

```text
Create 20 exam questions from the DOCUMENT for the people named under "Who is trained" in the COMPANY SHEET.

Rules:
- Use only what the DOCUMENT says. If it is not enough for 20 good questions, create fewer.
- Ask about the right behaviour in a situation, not about legal sections or definitions.
- Exactly 4 answers per question. 16 questions with exactly one correct answer ("single"), 4 with two or three correct ones ("multi"). With fewer questions, keep the ratio.
- Wrong answers are plausible mistakes, not nonsense. All answers of a question have a similar length.
- Spread the position of the correct answer evenly, but without a visible pattern. No "all of the above", no double negatives.
- "explanation": one or two sentences on why the answer is right.
- "instructor_note": the place in the DOCUMENT the question is based on (heading or short quote).
- Tone and wording as in the COMPANY SHEET.

Answer only with valid JSON in exactly this form, with no text before or after it:

{
  "pools": [
    {
      "name": "Title of the training",
      "description": "One sentence on what it covers.",
      "questions": [
        {
          "original_number": 1,
          "text": "Question?",
          "question_type": "single",
          "explanation": "Why the answer is right.",
          "instructor_note": "Source: …",
          "answers": [
            {"text": "Answer 1", "is_correct": false},
            {"text": "Answer 2", "is_correct": true},
            {"text": "Answer 3", "is_correct": false},
            {"text": "Answer 4", "is_correct": false}
          ]
        }
      ]
    }
  ]
}

COMPANY SHEET:
(paste here)

DOCUMENT:
(paste here)
```

Save the answer as `questions.json` and import it with **Pools → Import pools**. The preview names every question that does not fit, with the reason.

## 3. Cross-check

In a **new** chat, ideally with a different AI:

```text
Check the QUESTIONS against the DOCUMENT. You did not write the questions; you are looking for mistakes.

Answer with two tables (number, problem, suggestion):
A) Wrong: an answer is marked wrongly, is ambiguous or contradicts the DOCUMENT.
B) Improve: at most five important points. Leave out matters of style.

Check:
- Does the DOCUMENT really say what the correct answer says? Name the place.
- Could an answer marked wrong also be right?
- Does the question contain anything that is not in the DOCUMENT?
- Does the length or wording give the correct answer away?
If there are no problems, say so. Do not invent any.

DOCUMENT:
(paste here)

QUESTIONS:
(paste questions.json here)
```

The cross-check finds mistakes, but it does not replace the person who approves the content.

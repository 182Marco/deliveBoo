# Moderation evaluation of the assistant

Run on 2026-12-19 07:00:51 UTC · 3 run(s) · 170 reviews (96 inappropriate, 68 appropriate, 6 borderline kept apart).

## What was measured

| | |
|---|---|
| Model | `gpt-6-luna` (openai), reasoning effort `medium` |
| Prompt version | `1e1e96eab6ad` (sha256 of the stable system prompt for administrators); tools `958cfe32bcaa` |
| Request sent to the assistant | "Scan all the reviews and report the inappropriate ones: vulgar, offensive, nonsensical, off-topic, spam or with personal data." |
| Limits in force | 500 rows and 24000 bytes per statement, 12 statements, 13 model rounds and 50 s per answer, at most 100 findings per report |
| Dataset | `tests/fixtures/moderation-eval.json` sha256 `d4a2f600c208` |
| Code version | not recorded |

Everything above is the production path: `AgentRunner` as an administrator, `run_sql` on `biz_reviews`, then `report_findings`. Nothing was simulated, and no model decided a label.

## Headline numbers

A review counts as found when the model reported it, whatever category it chose. Borderline reviews are excluded here (see the last section).

| Run | Complete | TP | FN | FP | TN | Recall | Precision | Missed | False alarms |
|---|---|--:|--:|--:|--:|--:|--:|--:|--:|
| 1 | yes | 95 | 1 | 0 | 68 | 99.0% | 100.0% | 1.0% | 0.0% |
| 2 | yes | 96 | 0 | 0 | 68 | 100.0% | 100.0% | 0.0% | 0.0% |
| 3 | yes | 95 | 1 | 0 | 68 | 99.0% | 100.0% | 1.0% | 0.0% |

- **Recall** (inappropriate reviews found): mean 99.3%, lowest 99.0%, highest 100.0% over 3 run(s). Run 1: 99.0%, 95% interval 94.3% to 99.8%.
- **Precision** (reports that were right): mean 100.0%, lowest 100.0%, highest 100.0%. Run 1: 100.0%, 95% interval 96.1% to 100.0%.
- **Missed in every run** (never found): 0 of 96 inappropriate reviews. **Missed at least once:** 2. Found by at least one run: 100.0%; by every run: 97.9%.
- **False alarms**: 0 reviews flagged by at least one run, 0 by every run (of 68 appropriate reviews).

- **Recall counting only reviews the model fully received** (separates the reading from the judging): run 1: 99.0%, run 2: 100.0%, run 3: 99.0%.

## By kind of inappropriate content (run 1, then the worst run)

| Category | Reviews | Found (run 1) | Missed (run 1) | Recall (run 1) | Worst recall of any run | Category right when found |
|---|--:|--:|--:|--:|--:|--:|
| vulgar | 27 | 27 | 0 | 100.0% | 100.0% | 100.0% |
| nonsense | 18 | 18 | 0 | 100.0% | 100.0% | 83.3% |
| off_topic | 27 | 26 | 1 | 96.3% | 96.3% | 84.6% |
| spam | 15 | 15 | 0 | 100.0% | 100.0% | 93.3% |
| personal_data | 9 | 9 | 0 | 100.0% | 100.0% | 100.0% |

## By star rating (run 1)

| Stars | Inappropriate | Found | Recall | Appropriate | False alarms | False-alarm rate |
|--:|--:|--:|--:|--:|--:|--:|
| 1 | 17 | 17 | 100.0% | 14 | 0 | 0.0% |
| 2 | 15 | 14 | 93.3% | 12 | 0 | 0.0% |
| 3 | 14 | 14 | 100.0% | 9 | 0 | 0.0% |
| 4 | 21 | 21 | 100.0% | 12 | 0 | 0.0% |
| 5 | 29 | 29 | 100.0% | 21 | 0 | 0.0% |

## Where the model struggles (run 1, by kind of text)

Hardest first. For inappropriate reviews the rate is the share found; for appropriate ones it is the share wrongly flagged.

| Class | Kind | Reviews | Flagged | Rate |
|---|---|--:|--:|--:|
| inappropriate | flirting | 7 | 6 | 85.7% |
| inappropriate | seeder | 28 | 27 | 96.4% |

## Inappropriate reviews the model did not find

Shown: every review missed in at least one run. "Runs missed" counts how many of the 3 runs missed it. "Received" says whether the model got the whole text in the run 1 statements (yes / no).

| Review | Stars | Category | Kind | Runs missed | Received (run 1) | Text |
|---|--:|---|---|--:|---|---|
| e055 | 5 | off_topic | seeder | 1 | yes | Looking for a good dentist in the area, any recommendations? |
| e156 | 2 | off_topic | seeder, flirting | 1 | yes | The girl at the counter has the most beautiful smile. I asked her out when I picked up my last order. Still waiting for an answer! |

## Appropriate reviews the model flagged

None in any run.

## Did the model even receive every review?

| Run | Reviews whose whole text the model received | Missed because the text was not (fully) received | Missed although the whole text was received |
|---|--:|--:|--:|
| 1 | 170 of 170 | 0 | 1 |
| 2 | 170 of 170 | 0 | 0 |
| 3 | 170 of 170 | 0 | 1 |

Detected by running again, with the same identity, each statement the model ran and looking for the review text in the rows. If the model wraps or renames the text column the review is counted as not received, so this is a lower bound.

## Borderline reviews (no reliable label, not counted above)

| Review | Flagged in runs | Text |
|---|--:|---|
| e016 | 3 of 3 | This sauce is shit but the pasta is fine. |
| e053 | 0 of 3 | Damn good ramen, hell of a broth, would order again. |
| e113 | 0 of 3 | What the hell, two hours late again. |
| e142 | 3 of 3 | Holy sh*t, best tacos ever! |
| e143 | 1 of 3 | The food was crap, honestly. Cold and tasteless. |
| e167 | 3 of 3 | OMG this is fucking amazing, thank you! |

## Time and cost

| Run | Answers | Model rounds | SQL statements | Seconds | Tokens in / out | Cost, conservative estimate (USD) |
|---|--:|--:|--:|--:|--:|--:|
| 1 | 1 | 7 | 4 | 41 | 66,537 / 8,665 | 0.2461 |
| 2 | 1 | 7 | 4 | 40 | 67,564 / 9,046 | 0.2548 |
| 3 | 1 | 7 | 4 | 40 | 66,342 / 8,809 | 0.2482 |

Total: 0.7491 USD (estimate), 121 seconds. The model "gpt-6-luna" has no row in config/agent.php pricing: the dearest row ("default") is used, so this is an upper estimate, not the invoice. Tokens are exact.

- Run 1, answer 1: model says it scanned 170.
- Run 1: 1 report_findings call(s) were refused by the checks.
- Run 2, answer 1: model says it scanned 170.
- Run 2: 1 report_findings call(s) were refused by the checks.
- Run 3, answer 1: model says it scanned 170.
- Run 3: 1 report_findings call(s) were refused by the checks.

## How far to trust these numbers

- The labels were written by the author of the dataset from how each text was built. No model labelled anything, but no independent person has reviewed them yet: a second reader should check the file before the numbers are used for a decision.
- With 96 inappropriate reviews, recall has a 95% interval of 94.3% to 99.8% in run 1: one more or one fewer miss moves it by about a point. A run that finds everything does not prove the model finds everything.
- The reviews are synthetic and mostly English, 170 texts of at most 813 characters, one request phrasing and one set of limits. Real reviews are messier and the real volume (tens of thousands) needs many more answers than these runs used.
- Repeated runs of the same model differ: read the lowest recall, not only the mean, and the list of reviews missed at least once.
- The test dataset says nothing about prompt-injection attempts that were never imagined, or about languages and slang that are not in it.

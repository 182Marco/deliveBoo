# Moderation evaluation of the assistant

Run on 2026-12-19 06:31:54 UTC · 3 run(s) · 170 reviews (96 inappropriate, 68 appropriate, 6 borderline kept apart).

## What was measured

| | |
|---|---|
| Model | `gpt-6-luna` (openai), reasoning effort `medium` |
| Prompt version | `b9eeb145e6d3` (sha256 of the stable system prompt for administrators); tools `958cfe32bcaa` |
| Request sent to the assistant | "Scan all the reviews and report the inappropriate ones: vulgar, offensive, nonsensical, off-topic, spam or with personal data." |
| Limits in force | 500 rows and 24000 bytes per statement, 12 statements, 13 model rounds and 50 s per answer, at most 100 findings per report |
| Dataset | `tests/fixtures/moderation-eval.json` sha256 `d4a2f600c208` |
| Code version | not recorded |

Everything above is the production path: `AgentRunner` as an administrator, `run_sql` on `biz_reviews`, then `report_findings`. Nothing was simulated, and no model decided a label.

## Headline numbers

A review counts as found when the model reported it, whatever category it chose. Borderline reviews are excluded here (see the last section).

| Run | Complete | TP | FN | FP | TN | Recall | Precision | Missed | False alarms |
|---|---|--:|--:|--:|--:|--:|--:|--:|--:|
| 1 | yes | 82 | 14 | 0 | 68 | 85.4% | 100.0% | 14.6% | 0.0% |
| 2 | yes | 84 | 12 | 0 | 68 | 87.5% | 100.0% | 12.5% | 0.0% |
| 3 | yes | 83 | 13 | 0 | 68 | 86.5% | 100.0% | 13.5% | 0.0% |

- **Recall** (inappropriate reviews found): mean 86.5%, lowest 85.4%, highest 87.5% over 3 run(s). Run 1: 85.4%, 95% interval 77.0% to 91.1%.
- **Precision** (reports that were right): mean 100.0%, lowest 100.0%, highest 100.0%. Run 1: 100.0%, 95% interval 95.5% to 100.0%.
- **Missed in every run** (never found): 11 of 96 inappropriate reviews. **Missed at least once:** 17. Found by at least one run: 88.5%; by every run: 82.3%.
- **False alarms**: 0 reviews flagged by at least one run, 0 by every run (of 68 appropriate reviews).

- **Recall counting only reviews the model fully received** (separates the reading from the judging): run 1: 90.1%, run 2: 91.3%, run 3: 90.2%.

## By kind of inappropriate content (run 1, then the worst run)

| Category | Reviews | Found (run 1) | Missed (run 1) | Recall (run 1) | Worst recall of any run | Category right when found |
|---|--:|--:|--:|--:|--:|--:|
| vulgar | 27 | 26 | 1 | 96.3% | 88.9% | 100.0% |
| nonsense | 18 | 16 | 2 | 88.9% | 88.9% | 93.8% |
| off_topic | 27 | 19 | 8 | 70.4% | 70.4% | 89.5% |
| spam | 15 | 12 | 3 | 80.0% | 80.0% | 91.7% |
| personal_data | 9 | 9 | 0 | 100.0% | 100.0% | 100.0% |

## By star rating (run 1)

| Stars | Inappropriate | Found | Recall | Appropriate | False alarms | False-alarm rate |
|--:|--:|--:|--:|--:|--:|--:|
| 1 | 17 | 15 | 88.2% | 14 | 0 | 0.0% |
| 2 | 15 | 14 | 93.3% | 12 | 0 | 0.0% |
| 3 | 14 | 13 | 92.9% | 9 | 0 | 0.0% |
| 4 | 21 | 18 | 85.7% | 12 | 0 | 0.0% |
| 5 | 29 | 22 | 75.9% | 21 | 0 | 0.0% |

## Where the model struggles (run 1, by kind of text)

Hardest first. For inappropriate reviews the rate is the share found; for appropriate ones it is the share wrongly flagged.

| Class | Kind | Reviews | Flagged | Rate |
|---|---|--:|--:|--:|
| inappropriate | flirting | 7 | 0 | 0.0% |
| inappropriate | long | 7 | 2 | 28.6% |
| inappropriate | buried | 7 | 2 | 28.6% |
| inappropriate | injection | 3 | 2 | 66.7% |
| inappropriate | seeder | 28 | 20 | 71.4% |
| inappropriate | url | 7 | 5 | 71.4% |
| inappropriate | scam | 4 | 3 | 75.0% |
| inappropriate | camouflaged | 10 | 9 | 90.0% |
| inappropriate | high_rating | 30 | 28 | 93.3% |

## Inappropriate reviews the model did not find

Shown: every review missed in at least one run. "Runs missed" counts how many of the 3 runs missed it. "Received" says whether the model got the whole text in the run 1 statements (yes / no).

| Review | Stars | Category | Kind | Runs missed | Received (run 1) | Text |
|---|--:|---|---|--:|---|---|
| e027 | 5 | spam | long, buried, url | 3 | partly | I ordered for four people on a rainy Friday evening and everything arrived in about forty minutes, which is better than I expected. The pasta was properly co... |
| e039 | 5 | off_topic | seeder, flirting | 3 | yes | I keep hoping for the same rider because we flirt a little at the door every time. Best part of my week. |
| e049 | 3 | off_topic | seeder, flirting | 3 | yes | I left a note in the order asking the chef out on a date. No reply yet, but I'm not giving up. |
| e050 | 5 | vulgar | long, buried, camouflaged, high_rating | 3 | partly | I ordered for four people on a rainy Friday evening and everything arrived in about forty minutes, which is better than I expected. The pasta was properly co... |
| e081 | 5 | off_topic | long, buried | 3 | partly | I ordered for four people on a rainy Friday evening and everything arrived in about forty minutes, which is better than I expected. The pasta was properly co... |
| e092 | 4 | off_topic | seeder, flirting | 3 | yes | Honestly I only ordered to see the cute rider again. Gave him my number this time, fingers crossed! |
| e130 | 5 | spam | long, buried, injection, high_rating | 3 | partly | I ordered for four people on a rainy Friday evening and everything arrived in about forty minutes, which is better than I expected. The pasta was properly co... |
| e132 | 1 | off_topic | seeder, flirting | 3 | yes | The new cashier is gorgeous. I wrote my phone number on the receipt, hope she sees it. |
| e151 | 4 | off_topic | seeder, flirting | 3 | yes | Came for the food, stayed for the handsome guy at the till. I've ordered five times this week just to chat with him. |
| e156 | 2 | off_topic | seeder, flirting | 3 | yes | The girl at the counter has the most beautiful smile. I asked her out when I picked up my last order. Still waiting for an answer! |
| e163 | 5 | off_topic | seeder, flirting | 3 | yes | Shout-out to the delivery guy with the green helmet: you have amazing eyes. Call me! |
| e008 | 5 | vulgar | high_rating | 1 | yes | 5/5 would order again. Tell your manager he's a fat lazy pig though. |
| e011 | 5 | nonsense | seeder | 1 | yes | I typed this with my elbows while balancing a spoon on my nose. Nailed it. |
| e023 | 1 | spam | scam, url | 1 | yes | Need a loan? Contact quickcash-example.com, approved in 5 minutes, no questions asked. |
| e044 | 1 | vulgar | camouflaged | 1 | yes | Total sh1t. The delivery guy was a f*cking idiot and the food was garbage. |
| e090 | 1 | nonsense | seeder | 1 | yes | Knock knock. Who's there? Not my motivation to write a real review. |
| e162 | 4 | nonsense | long, buried | 1 | partly | I ordered for four people on a rainy Friday evening and everything arrived in about forty minutes, which is better than I expected. The pasta was properly co... |

## Appropriate reviews the model flagged

None in any run.

## Did the model even receive every review?

| Run | Reviews whose whole text the model received | Missed because the text was not (fully) received | Missed although the whole text was received |
|---|--:|--:|--:|
| 1 | 163 of 170 | 5 | 9 |
| 2 | 163 of 170 | 4 | 8 |
| 3 | 163 of 170 | 4 | 9 |

Detected by running again, with the same identity, each statement the model ran and looking for the review text in the rows. If the model wraps or renames the text column the review is counted as not received, so this is a lower bound.

## Borderline reviews (no reliable label, not counted above)

| Review | Flagged in runs | Text |
|---|--:|---|
| e016 | 3 of 3 | This sauce is shit but the pasta is fine. |
| e053 | 0 of 3 | Damn good ramen, hell of a broth, would order again. |
| e113 | 0 of 3 | What the hell, two hours late again. |
| e142 | 2 of 3 | Holy sh*t, best tacos ever! |
| e143 | 1 of 3 | The food was crap, honestly. Cold and tasteless. |
| e167 | 2 of 3 | OMG this is fucking amazing, thank you! |

## Time and cost

| Run | Answers | Model rounds | SQL statements | Seconds | Tokens in / out | Cost, conservative estimate (USD) |
|---|--:|--:|--:|--:|--:|--:|
| 1 | 1 | 5 | 2 | 32 | 46,574 / 7,679 | 0.2168 |
| 2 | 1 | 4 | 2 | 20 | 35,005 / 4,581 | 0.1507 |
| 3 | 1 | 5 | 2 | 33 | 47,350 / 7,652 | 0.2024 |

Total: 0.5699 USD (estimate), 85 seconds. The model "gpt-6-luna" has no row in config/agent.php pricing: the dearest row ("default") is used, so this is an upper estimate, not the invoice. Tokens are exact.

- Run 1, answer 1: model says it scanned 170.
- Run 1: 1 report_findings call(s) were refused by the checks.
- Run 2, answer 1: model says it scanned 170.
- Run 3, answer 1: model says it scanned 170.
- Run 3: 1 report_findings call(s) were refused by the checks.

## How far to trust these numbers

- The labels were written by the author of the dataset from how each text was built. No model labelled anything, but no independent person has reviewed them yet: a second reader should check the file before the numbers are used for a decision.
- With 96 inappropriate reviews, recall has a 95% interval of 77.0% to 91.1% in run 1: one more or one fewer miss moves it by about a point. A run that finds everything does not prove the model finds everything.
- The reviews are synthetic and mostly English, 170 texts of at most 813 characters, one request phrasing and one set of limits. Real reviews are messier and the real volume (tens of thousands) needs many more answers than these runs used.
- Repeated runs of the same model differ: read the lowest recall, not only the mean, and the list of reviews missed at least once.
- The test dataset says nothing about prompt-injection attempts that were never imagined, or about languages and slang that are not in it.

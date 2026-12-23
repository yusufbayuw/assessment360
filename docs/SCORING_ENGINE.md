# Scoring engine

The scoring service uses the versioned instrument and frozen scoring policy. Engine version 1 reports scores on a 0–100 scale. The same frozen data and valid submitted answers reproduce the same rounded aggregate.

1. Normalize numeric ratings from their configured range. Choice scores use the minimum and maximum configured option scores. Multiple choice uses the arithmetic mean of the chosen option scores. Reverse-scored items use 100 minus the normalized score.
2. Include only scored, active questions. Text questions carry zero weight. A selected Tidak Berlaku answer is omitted from the applicable question weights. Each indicator score uses the weighted mean of the applicable scored questions.
3. Under the strict policy, a missing scored answer prevents an indicator score. The omit-optional policy can omit unanswered optional questions. To release category metrics, use one common cohort whose submissions have scores for every positively weighted indicator.
4. Combine indicator and dimension scores using their configured weights. Average eligible scores for the category and apply the minimum response threshold. The engine distinguishes missing, insufficient, suppressed, not applicable, and valid outcomes.
5. Compute the overall score from the frozen weighted category scores only when every positively weighted category is valid. Category weights always retain their original allocation. Dimension and indicator totals also require corresponding codes and labels in every weighted category. Self-assessment can carry configured weight. Its legacy gap compares self with the valid overall score; the optional frozen period interpretation policy can instead display the gap from the weighted, released non-self scores or hide the gap without changing the scoring engine.

Each positive sibling weight set totals 100. Zero-weight sets support purely qualitative sections. Each participant configuration's category weights, including any weighted self-assessment, total 100. Scoring pauses if an instrument checksum or engine version fails validation.

Finalization writes the report inputs' comparability key and report checksum. Publication exposes the already finalized values after an explicit approval. History compares published results for the same employee and exact comparison key.

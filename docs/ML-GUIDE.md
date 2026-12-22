# Recorded blood unit release forecasting

Open **Release forecast** in the staff workspace. Red Cross Administrator and Report Viewer have `reports.read` access. The forecast estimates recorded releases over seven Philippine calendar days for one exact blood type, component, and storage location.

Set the blood type, component and location for one existing inventory group. Leave the two coverage dates empty until the team verifies the history. With insufficient data, the staff page reports actual releases for the last seven completed Philippine days, plus totals and days with releases across the previous 365 completed days. These counts cannot establish whether the records are complete. Training fixtures remain isolated from normal requests.

## Prepare the history

Use actual `release` events recorded through the inventory workflow. Verify the exact stock labels and confirm complete recording across a contiguous period. The model requires 84–365 completed Philippine days and releases on at least seven distinct days. Review corrections, gaps, stockouts, and recording changes. Inside that verified period an event-free day counts as zero. Keep donor details and filtering metadata unrelated to the stock group out of the analysis.

Configure these variables in `backend/.env` using your verified values. Update the end date only after confirming the latest completed Philippine day.

| Variable | Value |
| --- | --- |
| `RELEASE_FORECAST_BLOOD_TYPE` | One recorded blood type such as `O+` |
| `RELEASE_FORECAST_COMPONENT` | Exact component label |
| `RELEASE_FORECAST_LOCATION` | Exact storage location |
| `RELEASE_FORECAST_COMPLETE_FROM` | First verified day, YYYY-MM-DD |
| `RELEASE_FORECAST_COMPLETE_THROUGH` | Most recent verified completed day, YYYY-MM-DD |

Restart the server after environment changes. From the project root run:

```powershell
Push-Location backend
& '..\.tools\php84\php.exe' artisan forecast:releases --isolated=1 --no-interaction
Pop-Location
```

Use your installed `php` if you do not use the portable runtime. The command writes an aggregate artifact under private Laravel storage. A missing, invalid, or stale artifact produces a status instead of predictions. This first release uses manual retraining after verification of each new coverage date. The public site continues to use administrator-approved snapshots and inventory alerts continue to use recorded stock.

## How to read the results

The trained method fits a daily count for each weekday and shrinks it toward the recent 28-day average. The regularization helps keep estimates closer to recent usage when weekday information is limited. The baseline predicts that same recent average every day. Each method predicts three successive seven-day evaluation blocks, fitting only on days before the block. Mean absolute error (MAE) is the average absolute difference in units. The lower-error method is selected, with ties going to the baseline. The selected method uses the latest verified history for the next forecast.

Evaluation scores support method selection and come from those same comparison weeks. Before relying on the forecast for a pilot, track errors on new dates and review unusual periods with the staff responsible for the data. Forecasts describe fulfilled recorded releases. Stockouts can suppress releases while demand stays high, and confirmed transfusions are a separate outcome. Staff make release, clinical, and publication decisions.

See [time-aware evaluation](https://scikit-learn.org/stable/auto_examples/applications/plot_time_series_lagged_features.html) and [ridge regression](https://scikit-learn.org/stable/modules/generated/sklearn.linear_model.Ridge.html) for the methodology. The implementation runs in PHP.

The [API guide](API-GUIDE.md) documents the endpoint and response states.

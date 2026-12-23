# Special Days import regression cases

Run the SpecialDayImportTest and SpecialDayDateValidationTest classes with JEM_TEST_JOOMLA_ROOT set to a Joomla 5 or 6 tree and pdo_sqlite enabled. Run ExternalCsvQuotingTest for CSV transport details. The model tests use SQLite in memory. The manual checks below need a disposable site.

## Manual checks

Configure a non-blocking Holiday type and a blocking Closed type. Enable Special Days and use a semicolon as the CSV separator. Repeat the CSV checks in the admin import preview and the direct CSV forms in the backend and frontend. Use the actual IDs on the test site.

| Input or operation | Expected result |
| --- | --- |
| Closed from 2028-02-26 to 2028-03-05, weekdays Sunday or 0 | Only 27 February and 5 March match. Empty weekdays matches all nine dates. |
| Weekdays 7, Sundey, 1.7, delimiters only, or Sat,Sundey | Reject the row with a warning. No matching dates or unexpected calendar blocks. Other valid rows can be stored. |
| Name Holiday with the ID of Closed, or an unknown positive ID | Reject the row. A matching pair, a valid ID alone and a known name alone are accepted. |
| No type with a configured admin fallback | Use the selected type. An unknown name with a configured fallback produces a preview note. |
| show_dates=0, article_id, url, access, published and their supported aliases | Preserve the selected link and view level. Hiding dates affects the legend only. |
| Repeat an identical row without an ID, including country es | Store once. A different destination URL or article is a distinct rule. |
| New record with no end column or with an empty end cell | End equals start. Invalid dates are rejected and a reversed complete pair is reordered with a note. |
| Replace using just id and title | Keep dates, type, weekdays, description, links, location, publication status and access. |
| Replace with an empty description, empty weekdays and published=0 | Clear the description, warn about all weekdays and unpublish. A missing column retains the old value. |
| Change only one end of a date range | Reject a partial change that reverses the range. Sending an empty end date sets it to the effective start. |
| Edit an omitted field or delete the target between preview and save | Preserve the newer value. Do not recreate the deleted target from partial data. |
| Optional weekday column first appears in row two of JSON or XML | Reject a typo in that row and retain the correct filter on subsequent records. |
| Review and remap before committing | Reapply the same rules, preserve explicit blanks and include invalid rows in the error count. |

Check the saved records, the legend and the actual calendar dates. Do not infer successful storage from preview totals alone.

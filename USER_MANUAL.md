# CELCO IMS user manual

## Sign in and find work

Sign in with your CELCO username or the email address saved on your account, together with your password. Your account menu contains password change and sign-out. The sidebar lists the functions your role can access. An administrator manages accounts, employee assignments, roles and permissions. Every page and transaction action checks the current account on the server.

The overview shows material and warehouse counts, stock exceptions, requisitions, activities and charts. The date range applies to dated activity. Current balances describe present stock. The monthly receipt and issue chart counts distinct documents. Availability uses GOOD stock. The notification bell shows unread events and links to history.

## Set up the catalogs

Choose **Add**, **View** or **Edit** to work on a record in a dialog above the current list. Save the form and confirm the action. If a field needs correction, the dialog displays the error and keeps your entries. Close the dialog to return to the same filtered list.

The record details show **Archive** or **Reactivate** for catalogs with an active status. For an unused unit or project, choose **Delete** and check the record name in the confirmation. **Cancel** or **Escape** dismisses the confirmation and keeps the record.

Choose **Add**, **View** or **Edit** to work on a record in a dialog above the current list. Save the form and confirm the action. If a field needs correction, the dialog displays the error and keeps your entries. Close the dialog to return to the same filtered list.

The record details show **Archive** or **Reactivate** for catalogs with an active status. For an unused unit or project, choose **Delete** and check the record name in the confirmation. **Cancel** or **Escape** dismisses the confirmation and keeps the record.

Create units, categories, warehouses, departments, employees, suppliers and projects under the directory modules. Create a material with a unique code, category, unit and minimum stock level. A blank material code generates one. Choose serial tracking before recording transactions. Open a material or warehouse to see balances and recent movements. Use the active field to archive or reactivate records. An unused unit or project can be removed when its references allow it.

In **Materials → Import Excel**, choose a workbook and select **Preview workbook** to validate its rows. Use one worksheet with up to 500 material rows and a workbook up to 2 MB. Use the existing category name and unit code and enter literal values in the cells. Start with create mode or explicitly choose to update matching codes. Correct any errors listed in the Validation column and upload the revised file. When all rows pass, select **Import materials** above the preview and confirm within 20 minutes. The result shows how many materials were created, updated or unchanged. A row that changes after preview requires another preview. Stock quantities are entered through stock documents.

## Receive and issue stock

All stock transaction tabs start with a material-selection step. Select materials and choose **Proceed to details**; each line then shows the fields relevant to that transaction, including its warehouse, condition and serial details where applicable.

1. Open **Stock transactions** and choose the **Receiving** tab to create a receipt. For the initial physical balance, choose the **Opening balance** tab with the authorized opening-balance permission.
2. Enter the document date, reference, supplier and receiving warehouse once. Select the materials to receive and choose **Proceed to details**. Enter each selected material's quantity, unit cost including 12% VAT, condition, serial numbers (one per line) and line remarks. On save, the system removes the VAT component (gross cost ÷ 1.12) and stores/displays the VAT-exclusive unit cost. When editing a saved receipt draft, enter the VAT-exclusive cost shown; it will not be deducted again.
3. Save the draft and review it. The author can edit or cancel a draft. Confirm **Post document** to update stock and its movement ledger. Open the resulting document to print.
4. Approving a requisition automatically creates a linked issuance draft for the approved quantities. Warehouse staff review it, complete serial details, and post it; stock changes only when posted. Use **Prepare issuance** for older approved requests or later partial releases. For a direct issue, choose **Issuance** in **Stock transactions**, select materials and proceed to details. Enter line quantities, source warehouse, condition, serials and remarks, plus the receiving employee and other required document details. Only GOOD stock may be issued. The server checks availability and remaining approved quantities again at posting time.

## Request and approve materials

Create a requisition with the department, warehouse, project and purpose. Select materials available at that warehouse and choose **Proceed to details**. Enter each requested quantity and remarks; materials measured in meters also require an installee or installation name. A requester uses their employee's department. An authorized account administrator can enter a request for another eligible user. Submit for approval. Stock remains available until a posted issuance consumes it.

The person named as requester cannot approve their own request. Another approver, including an administrator who entered the request for that person, records an approved quantity on each line. Approval creates an editable issuance draft, but does not change stock. If the requester has no active employee linked, the approver chooses a receiving employee in the request's department. Warehouse staff review the draft, add serial numbers for tracked items, and post it to release only the approved quantity. A line can be approved at zero. Rejection requires a reason. The requester can cancel an eligible draft or submitted request. The detail page shows availability, decisions, approved quantities, issued quantities and quantities outstanding. The system updates partial and full fulfillment when issues post. Reversing a linked issue recalculates fulfillment.

## Return, transfer and dispose

Use the **Returns**, **Transfers** and **Disposals** tabs in **Stock transactions** for these workflows. Select the materials and choose **Proceed to details** before entering line quantities and transaction-specific fields. For a return, select the original posted issuance line, employee, warehouse, reason and actual condition. The cumulative returned amount cannot exceed the quantity issued. A serialized return must match the original issue and the serial's current lifecycle. DAMAGED, DEFECTIVE and SCRAP stock is tracked separately from usable GOOD stock.

A transfer moves a line between warehouses or between conditions at a warehouse. Select both locations and conditions. A posted transfer records both movements in one transaction. Enter inspection remarks on the document or line when reclassifying material.

The **Disposals** tab lists non-good stock for review. Create a disposal draft, enter the inspection or disposal reason, and select the affected units. A second account with disposal permission approves and posts it. The serial register shows the present location, condition and history of tracked equipment.

## Count a warehouse and correct stock

Start a counting session for a warehouse and print the full sheet. The system records material and condition balances and the warehouse's latest movement. Enter physical quantities, including observed zeros, and list observed serials for tracked equipment. Explain discrepancies and save each page before moving to the next page. Submit the completed session for review.

A different count approver reviews the variances. Approval posts a linked adjustment for discrepancies. Matching counts can close without a stock change. If a movement occurred after the snapshot, cancel the obsolete count and start a new one. A submitted count can be reopened for entry corrections before approval. Use a transfer to correct the recorded location of equipment already held at another location, then recount.

An authorized user can enter a separate manual adjustment with its direction, location and reason. To correct a posted stock document, use **Reverse document** with a reason. The original remains in history. Resolve later dependent movements and outstanding returns first. Correct a posted physical count through another reviewed count.

## Reports, alerts and settings

### Monthly workbooks

Open **Reports → Monthly workbooks** to review the warehouse and office figures saved for a reporting month. Select a worksheet, the combined material list, or the meter register. Search by description, serial number, or another saved cell value. Open a row for its original values and worksheet row number. Use **Print preview** to print the selection, or narrow the search if you need a smaller PDF.

On a material row, **Add material from row** fills in the item name and any usable reorder level. Choose the unit and category, review the fields, and save the material. Stock quantities enter the ledger through posted stock documents.

### CELCO paper forms

For an unused paper copy, open **Reports → Blank paper forms**, choose one of the eight forms and select **Print preview** or **Download PDF**. Each blank form fits one A4 sheet. The receiving report uses landscape orientation.

Open a requisition, posted transaction or draft and select **CELCO paper form**. **Print preview** displays the ruled sheet and **PDF** downloads it. The document number and status identify the source. Signature lines use recorded names where available and leave room for a physical signature.

| Open this record | Available paper |
| --- | --- |
| Requisition | Materials Requisition Slip or Office Supplies/Spare Parts Requisition Slip |
| Issuance | Material Charge Ticket or Office Supplies/Spare Parts Issuance Slip |
| Receiving | Materials & Supplies Receiving Report or Material Salvage Ticket for recovered equipment |
| Return | Material Credit Ticket or Material Salvage Ticket |
| Material | Bin Card by warehouse, stock condition and posting-date range |

Choose **Fill paper fields** from a document preview to enter additional references, delivered quantities, printed requisition prices, or invoice VAT figures where the selected form calls for them. These values belong to that print copy for 30 minutes. Download the PDF to retain the completed copy. Accepted receipt quantities come from the inventory document. Line amounts use entered unit costs and quantities, rounded to two decimal places per line. A missing cost leaves its amount and the overall total blank.

On **Materials → Add material**, the bin-card fields capture the stock number, item name, description and unit. Open a saved material and choose **Bin card** to see dated receipts, issues and running balances. For a restricted date range, the card carries forward the preceding posted balance. The Stock Card Report also links to the bin-card selector. Report print views and PDFs use the cooperative letterhead, ruled columns and configured signatory labels.

Choose a report and apply its available filters. The print view uses all matching rows within its size limit. PDF reports include page numbers. Excel and CSV are available from the report page. Quantity totals are grouped by unit. Stock reconciliation compares the current balance with the signed movement ledger. Until CELCO defines an accounting method, the valuation report explains the missing policy and provides inventory context.

Use the bell to view alerts and mark individual events or all events as read. Administrators can set company identity, logo, report headers and footer details, currency, document prefixes, default warehouse, notification preference and timeout. The audit trail records inventory, approval, account and setting changes. Passwords and setup credentials are excluded from the audit trail.


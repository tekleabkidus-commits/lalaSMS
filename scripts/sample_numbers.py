"""Makes web/public/sample-numbers.xlsx, the example people download before uploading their own numbers."""
from openpyxl import Workbook
from openpyxl.styles import Alignment, Font, PatternFill

w = Workbook(); s = w.active; s.title = 'Numbers'
base = Font(name='Arial', size=12)
s.append(['Phone number', None, 'Delete the examples in column A. Type or paste your own numbers there, one in each row.'])
for n in ('0900000001', '0900000002', '0900000003', '0700000001', '0700000002'): s.append([n])
# Text, so that Excel keeps the first 0.
s.column_dimensions['A'].number_format = '@'; s.column_dimensions['A'].width = 24
s.column_dimensions['B'].width = 3; s.column_dimensions['C'].width = 48
for r in range(2, 7): s.cell(r, 1).number_format = '@'; s.cell(r, 1).font = Font(name='Arial', size=12, color='0000FF')
s['A1'].font = Font(name='Arial', size=12, bold=True, color='FFFFFF'); s['A1'].fill = PatternFill('solid', start_color='16283E')
s['A1'].alignment = Alignment(vertical='center')
s['C1'].font = base; s['C1'].fill = PatternFill('solid', start_color='E9FBC4'); s['C1'].alignment = Alignment(wrap_text=True, vertical='center')
s.row_dimensions[1].height = 52; s.freeze_panes = 'A2'

h = w.create_sheet('How to')          # Only the first sheet is read, so this text never counts as numbers.
rows = [('How to fill this file', 'ይህን ፋይል እንዴት እንደሚሞሉ'),
        ('Put one phone number in each row of column A.', 'በA አምድ በእያንዳንዱ ረድፍ አንድ ስልክ ቁጥር ያስገቡ።'),
        ('Delete the example numbers first.', 'መጀመሪያ የምሳሌ ቁጥሮቹን ያጥፉ።'),
        ('No names are needed.', 'ስም አያስፈልግም።'),
        ('All of these are read correctly: 0911223344, 911223344, 251911223344, +251911223344.', 'እነዚህ ሁሉ በትክክል ይነበባሉ፦ 0911223344, 911223344, 251911223344, +251911223344።'),
        ('Repeated numbers are counted once.', 'የተደጋገመ ቁጥር አንድ ጊዜ ብቻ ይቆጠራል።'),
        ('Use up to 200,000 numbers in one file.', 'በአንድ ፋይል እስከ 200,000 ቁጥር ያስገቡ።'),
        ('Save as Excel (.xlsx), then choose the file in LalaSMS.', 'በExcel (.xlsx) ያስቀምጡ፣ ከዚያ ፋይሉን በLalaSMS ይምረጡ።')]
for i, r in enumerate(rows, 1):
    h.append(r)
    for c in h[i]: c.font = Font(name='Arial', size=12, bold=i == 1); c.alignment = Alignment(wrap_text=True, vertical='top')
h.column_dimensions['A'].width = h.column_dimensions['B'].width = 55
w.save('web/public/sample-numbers.xlsx')

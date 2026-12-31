cd /home/user/lynomia-hub
F=$(grep -rlE "purchase|Purchase|sales-watch|SalesWatch|SalesFollowUp|hub_notification_text|AlertCenter|alert_instances|TwoPeople|Odoo|companysales|DecisionCase|decisions.case|PayrollMonth|payroll|DateRange|route\('ceo|performance|SalesQuestion" tests/Feature tests/Unit | grep "Test.php$" | sort -u)
./vendor/bin/phpunit $F

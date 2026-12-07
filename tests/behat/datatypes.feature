@local @local_intellistream
Feature: IntelliStream datatype configuration
  As a site administrator
  I want to turn the export of a datatype on or off and record why
  So that I control which Moodle data goes to IntelliStream

  Background:
    Given the following config values are set as admin:
      | enabled | 0 | local_intellistream |

  Scenario: The datatype list shows the built-in datatypes with an edit link
    When I am on the "local_intellistream > Datatypes" page logged in as "admin"
    Then I should see "Datatypes"
    And I should see "user"
    And "Edit" "link" should exist

  @javascript
  Scenario: An administrator turns a datatype off and the change is logged
    Given I am on the "behat_custom" "local_intellistream > Datatype" page logged in as "admin"
    When I set the following fields to these values:
      | Enabled        | 0                       |
      | Custom columns | id, name                |
      | Notes          | Paused for the pilot    |
    And I press "Save changes"
    Then I should see "Datatype configuration saved."
    And "disabled" "text" should exist in the "behat_custom (custom)" "table_row"
    And I should see "Paused for the pilot"
    When I am on the "local_intellistream > Logs" page
    Then "enabled=0 custom_columns_len=8" "text" should exist in the "behat_custom" "table_row"

  Scenario: Cancel leaves the datatype unchanged
    Given I am on the "behat_custom" "local_intellistream > Datatype" page logged in as "admin"
    When I set the field "Notes" to "Not saved"
    And I press "Cancel"
    Then I should see "Datatypes"
    And I should not see "Not saved"
    And I should not see "behat_custom (custom)"

  Scenario: The add page lists only tables that may be added
    When I am on the "local_intellistream > Add table" page logged in as "admin"
    Then I should see "Choose a Moodle table to export"

  @javascript
  Scenario: No table is chosen until the administrator picks one
    Given I am on the "local_intellistream > Add table" page logged in as "admin"
    When I press "Next"
    Then I should see "You must supply a value here."
    And "Add table" "button" should not exist

  @javascript
  Scenario: Choosing a table opens the second step without saving
    Given I am on the "local_intellistream > Add table" page logged in as "admin"
    When I set the field "Table" to "course_request"
    And I press "Next"
    Then I should see "These columns are never exported: password"
    And "Add table" "button" should exist
    And I am on the "local_intellistream > Datatypes" page
    And I should not see "course_request (custom)"

  @javascript
  Scenario: An administrator adds a Moodle table with a change-time column
    Given I am on the "comments" "local_intellistream > Add table" page logged in as "admin"
    When I set the following fields to these values:
      | Change-time column | timecreated        |
      | Notes              | Wanted for reports |
    And I press "Add table"
    Then I should see "The table comments is added."
    And "comments (custom)" "table_row" should exist
    And I should see "Site administrator" in the "comments (custom)" "table_row"
    When I am on the "local_intellistream > Logs" page
    Then "added custom_table=comments" "text" should exist in the "comments" "table_row"

  Scenario: A table that holds configuration cannot be added
    When I am on the "config_plugins" "local_intellistream > Add table" page logged in as "admin"
    Then I should see "can hold credentials, configuration, messages, logs or plugin state"
    And "Add table" "button" should not exist

  Scenario: Credential columns of an added table are named before saving
    When I am on the "course_request" "local_intellistream > Add table" page logged in as "admin"
    Then I should see "These columns are never exported: password"

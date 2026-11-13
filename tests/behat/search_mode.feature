@filter @filter_dixeo_imageeditor @javascript
Feature: Search mode of the image editor
  In order to use an open-licence photo instead of generating one
  As a teacher
  I need a Search mode in the image editor

  Background:
    Given the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Tia       | Teacher  |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And the following "local_dixeo > terms acceptances" exist:
      | user     |
      | teacher1 |
    And the following "activities" exist:
      | activity | name   | course | idnumber |
      | page     | Leaves | C1     | page1    |
    And the "dixeo_imageeditor" filter is "on"
    And the following config values are set as admin:
      | image_generation_enabled      | 1             | local_dixeo |
      | image_generation_content_mode | generate_edit | local_dixeo |
    And the page "Leaves" shows an editable image

  Scenario: Search is offered with its cost notice, and is keyboard reachable
    Given I am on the "Leaves" "page activity" page logged in as "teacher1"
    When I click on ".dixeo-imageeditor-editbtn" "css_element"
    And I click on "Search" "text" in the ".dixeo-imageeditor-modal__mode-toggle" "css_element"
    Then I should see "Searching costs credits, but less than generating an image."
    And "Search open-source images" "field" should exist
    And the "Use this image" "button" should be disabled

  Scenario: Search is not offered while content images are disabled
    Given the following config values are set as admin:
      | image_generation_content_mode | disabled | local_dixeo |
    And I am on the "Leaves" "page activity" page logged in as "teacher1"
    When I click on ".dixeo-imageeditor-editbtn" "css_element"
    Then "[data-region='modal-root']" "css_element" should exist
    And ".dixeo-imageeditor-modal__mode-toggle" "css_element" should not exist

  Scenario: Search results still show after one lost results answer
    Given I am on the "Leaves" "page activity" page logged in as "teacher1"
    And the image editor search answers in the browser and loses the first "filter_dixeo_imageeditor_get_search_results" answer
    When I click on ".dixeo-imageeditor-editbtn" "css_element"
    And I click on "Search" "text" in the ".dixeo-imageeditor-modal__mode-toggle" "css_element"
    And I set the field "Search open-source images" to "leaf"
    And I click on "Search" "button" in the "[data-region='search-form']" "css_element"
    Then I should see "Green leaf" in the "[data-region='search-grid']" "css_element"
    And I should not see "The connection to the server was lost"

  Scenario: A lost answer to Use this image still follows the image job
    Given I am on the "Leaves" "page activity" page logged in as "teacher1"
    And the image editor search answers in the browser and loses the first "filter_dixeo_imageeditor_apply_search_result" answer
    When I click on ".dixeo-imageeditor-editbtn" "css_element"
    And I click on "Search" "text" in the ".dixeo-imageeditor-modal__mode-toggle" "css_element"
    And I set the field "Search open-source images" to "leaf"
    And I click on "Search" "button" in the "[data-region='search-form']" "css_element"
    And I click on "[data-region='search-grid'] [role='radio']" "css_element"
    And I press "Use this image"
    Then "[data-dixeo-imageeditor='1'].is-generating" "css_element" should exist
    And I should not see "The connection to the server was lost"
    And I wait until "[data-dixeo-imageeditor='1'] img[src*='rev=dixeosearchedstub']" "css_element" exists
    And "[data-dixeo-imageeditor='1'].is-generating" "css_element" should not exist

  Scenario: Use this image shows the caption and the Searched version without a reload
    Given I am on the "Leaves" "page activity" page logged in as "teacher1"
    And the image editor search answers in the browser
    When I click on ".dixeo-imageeditor-editbtn" "css_element"
    And I click on "Search" "text" in the ".dixeo-imageeditor-modal__mode-toggle" "css_element"
    And I set the field "Search open-source images" to "leaf"
    And I click on "Search" "button" in the "[data-region='search-form']" "css_element"
    And I click on "[data-region='search-grid'] [role='radio']" "css_element"
    And I press "Use this image"
    And I wait until "[data-dixeo-imageeditor='1'] img[src*='rev=dixeosearchedstub']" "css_element" exists
    Then I should see "Photo: Green leaf" in the ".dixeo-imageeditor-wrap + .dixeo-image-credit" "css_element"
    And I should see "Searched" in the "[data-region='history-section']" "css_element"

  Scenario: Restoring the original image removes the caption without a reload
    Given the image of the page "Leaves" was replaced by a searched image
    And I am on the "Leaves" "page activity" page logged in as "teacher1"
    And I should see "Photo: Green leaf" in the ".dixeo-imageeditor-wrap + .dixeo-image-credit" "css_element"
    When I click on ".dixeo-imageeditor-editbtn" "css_element"
    Then I should see "Searched" in the ".dixeo-imageeditor-modal__history-item:nth-child(1)" "css_element"
    And I should see "Original" in the ".dixeo-imageeditor-modal__history-item:nth-child(2)" "css_element"
    When I click on ".dixeo-imageeditor-modal__history-item:nth-child(2) .dixeo-imageeditor-modal__history-menu-toggle" "css_element"
    And I click on "Set as current image" "button" in the ".dixeo-imageeditor-modal__history-item:nth-child(2)" "css_element"
    Then ".dixeo-imageeditor-wrap + .dixeo-image-credit" "css_element" should not exist
    And I should see "Searched" in the "[data-region='history-section']" "css_element"

  Scenario: A manual edit of a searched image shows an adapted caption without a reload
    Given the image of the page "Leaves" was replaced by a searched image
    And I am on the "Leaves" "page activity" page logged in as "teacher1"
    When I click on ".dixeo-imageeditor-editbtn" "css_element"
    And I click on "[data-action='manual-edit-start']" "css_element"
    And I click on "[data-action='manual-rotate-cw']" "css_element"
    And I click on "[data-action='manual-save']" "css_element"
    Then I should see "Edited" in the ".dixeo-imageeditor-modal__history-item:nth-child(1)" "css_element"
    And I click on "Close" "button" in the ".modal-footer" "css_element"
    And I should see "Adapted from: Green leaf" in the ".dixeo-imageeditor-wrap + .dixeo-image-credit" "css_element"

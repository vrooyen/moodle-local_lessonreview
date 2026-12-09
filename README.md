# Local Lesson Review

A local plugin for Moodle that injects a dynamic "Review" button into the Lesson module, allowing students to review their completed attempts, including their answers and instructor feedback.

## Features
* Automatically injects a review button on completed lessons.
* Supports multiple lesson attempts, generating distinct review buttons for each completed attempt.
* Hides review buttons, and blocks the review page, while a student is in the middle of an attempt.
* Shows the path taken through the lesson in the order pages were first seen: every visit to a content page, and each question once with the final answer and the number of tries.
* Review button is generated if the Lesson is set to "Allow student review", the lesson is currently open to the student (dates, overrides, password, dependencies) and any set Activity Completion settings are met.

## Requirements
* Moodle 5.0 or later.

## Installation
1. Clone or download this repository.
2. Extract the folder into your Moodle installation at `/local/lessonreview`.
3. Log in as an administrator and complete the installation process, or run `php admin/cli/upgrade.php`.

## Usage
To enable the review button for a specific lesson:
1. Edit the Lesson activity settings.
2. Expand the **Flow control** section.
3. Set **Allow student review** to **Yes**.
4. Ensure the student has met the activity completion criteria.

## Settings
*Site administration > Plugins > Local plugins > Lesson Review*

* **Allow review after a failed completion** (off by default): when activity completion requires a passing grade, also allow review for students whose completion state is "complete, failed".

## License
This plugin is licensed under the [GNU General Public License v3.0](http://www.gnu.org/copyleft/gpl.html).
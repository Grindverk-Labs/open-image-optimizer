# FEEDBACK

## Setup screen
https://oio.local/wp-admin/options-general.php?page=open-optimizer-setup

### Processing
- Rewrite "Uploads finish normally, then are optimized in the background while an administrator has a wp-admin page open."
- "finish normally" is pretty confusing.
- We don't provide the user with a clear enough explanation for them to decide whether they want to enable this or not. The only real clue is the implied suggestion of enabling by having it on by default.

## Backups
- It's not really a backup. Rename the section "Original Images"
- Rewrite the other text to rewrite references to "backups"
- Do we allow the user to specify where to store the original images? I know we specify it in code, but do we expose that option to the user?

### Quality
We should explain that for the quality value sliders, higher numbers mean higher quality output, but also generally larger file sizes.

### Metadata
Introduce the section with a text block explaining what metadata is, where it might come from, and why we may want to preserve it. 

### Logs
Similar to the other sections, begin with an introduction of why you might want larger/smaller logs for longer/shorter periods of time.

Do we have an option for unlimited day?

### Access
We need to explain the implications of each option


## Queue
https://oio.local/wp-admin/upload.php?page=open-optimizer-queue

We should have the name of the plugin in most, if not all page titles so users don't get confused about which plugin is creating a specific admin screen. A personal pet peeve of mine when I'm evaluating similar addons.

- Should there be an option to clear/reset the queue?
- The "This Browser" card vaguely introduces the concept that the javascript-based optimization queues are tied to a browser. 
  - We should probably rename the card to explain these are the values for the queue currently in this browser
  - This is the first time I encountered the term "session" in the plugin. What do we mean by that? Is that the best term? If we are keeping it, would should explain what it is and how it relates to a processing queue.
  - Do we show multiple cards if multiple users are running queues?
  - Let's move the "Images are optimized in the browser of the person who queued them" section to before the card (s?) and rewrite this very plain language about if the user has to leave a specific window open or if they move about the site normally. Explain what happens if they completely close the site or log out.
  
## Bulk Optimization
https://oio.local/wp-admin/upload.php?page=open-optimizer-bulk  
- We should include the name of the plugin in the title or at least the word "image" so they know what they are optimizing.
- "Optimize many images" We already use the word "bulk" for these operations. Use "Bulk image operations" instead
- I find the explanations and descriptions here difficult to follow. And I don't think it really explains what happens if you didn't have "backup originals" turned on.

## Logs
https://oio.local/wp-admin/upload.php?page=open-optimizer-logs

- Again let's put the name of the plugin in the page title
- There is no "screen options" tab to let us set how many results per page. Research best practices and implement that option
- Is exporting logs still in our project plan?

## Menu organization
We've put the "tools" type options on the Media menu instead of in the Tools menu. I like it, but do some research to see if that is a normal pattern that users will expect.

## Tie into other WordPress screens

### Links from Media setting
https://oio.local/wp-admin/options-media.php  
- Since the plugin generates defined thumbnails, does it make sense to add a button here to link to our settings screen? Or maybe the bulk operations page?
- How do we handle changes to the defined image sizes? Is that an automatic operation? If so we should explain that somewhere?
- Is there a use case for exempting specific image sizes from optimization? Might be worth some online research to see if that would be valuable to users



## File organization

### file.php
site/app/public/wp-admin/includes/file.php  
- What is the purpose of this file?
- I see an entry for 'my-hacks.php' is that a real file? Why do we reference it?


## Hooks
- Review site/app/public/wp-content/plugins open-optimizer/docs/hooks.md and make sure it reflects the current state of the project
- If it does not, document how it differs from the current implementation, but don't change any code yet

## Constants and configuration
- Do we allow some of the global setting to configured in wp-config.php?
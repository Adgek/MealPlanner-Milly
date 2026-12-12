# Ingredient names

The meal planner's grocery list adds two ingredients together only when their
names match (case and spacing aside) and their units are spelled the same. So
"Tomato paste" in one recipe and "Tomato purée" in another are two lines at the
store. This list is the names to use, so every recipe the agent writes calls the
same thing the same way.

How to use it:

- If an ingredient is here, or one of its **other names** is, write the **Name**
  exactly as shown. Use the store section and pantry-basic value beside it too,
  unless the recipe clearly needs something else.
- If it isn't here, use the plain North American grocery name, in the same
  style: singular for produce you count ("Onion", "Lime"), plural for things sold
  several to a pack ("Tortillas", "Pitas", "Chicken thighs"), no brand, size,
  preparation or "fresh" unless it tells two products apart ("Fresh oregano"
  against "Dried oregano").
- A name that could mean two things is not on the list as another name, so read
  the recipe: "coriander" is Cilantro in a UK recipe's garnish and Ground coriander
  in a spice rub; "oregano" or "thyme" by a teaspoon is dried.
- Drop words that only describe the cooking: "Onion", not "Yellow onion, diced";
  "Parmesan", not "Freshly grated Parmigiano Reggiano". Keep words that change
  what is bought: "Red onion", "Smoked paprika", "Kosher salt".

`scripts/check_recipe.py` warns when a file uses one of the other names.

The app has no copy of this list yet. If the household ever wants the recipe
editor to suggest these names too, it would move into the app (as data, so it is
editable), and this file would become a copy tested against it, like the schema.

## Produce

| Name | Store section | Pantry basic | Other names (not these) |
|---|---|---|---|
| Onion | Produce | no | Yellow onion, Brown onion, Onions |
| Red onion | Produce | no | Purple onion, Spanish onion |
| Green onion | Produce | no | Scallion, Scallions, Spring onion, Spring onions, Green onions |
| Shallot | Produce | no | Shallots, Eschalot |
| Garlic | Produce | no | Garlic cloves, Garlic clove, Clove of garlic |
| Ginger | Produce | no | Fresh ginger, Ginger root, Root ginger |
| Bell pepper | Produce | no | Capsicum, Sweet pepper, Bell peppers, Red pepper, Green pepper |
| Jalapeño | Produce | no | Jalapeno, Jalapeños, Jalapenos |
| Chili pepper | Produce | no | Fresh chilli, Red chilli, Chilli, Chile pepper |
| Tomato | Produce | no | Tomatoes, Vine tomatoes |
| Cherry tomatoes | Produce | no | Grape tomatoes |
| Potato | Produce | no | Potatoes, Russet potato, Baking potato |
| Sweet potato | Produce | no | Sweet potatoes, Yam, Kumara |
| Carrot | Produce | no | Carrots |
| Celery | Produce | no | Celery stalks, Celery sticks |
| Zucchini | Produce | no | Courgette, Courgettes |
| Eggplant | Produce | no | Aubergine |
| Cucumber | Produce | no | Cucumbers |
| English cucumber | Produce | no | Seedless cucumber, Hothouse cucumber |
| Cauliflower | Produce | no | Cauliflower florets |
| Broccoli | Produce | no | Broccoli florets |
| Spinach | Produce | no | Baby spinach, Fresh spinach |
| Lettuce | Produce | no | Iceberg lettuce |
| Cabbage | Produce | no | Green cabbage, White cabbage |
| Mushrooms | Produce | no | Button mushrooms, White mushrooms, Cremini mushrooms |
| Fennel bulb | Produce | no | Fennel, Florence fennel |
| Avocado | Produce | no | Avocados |
| Lemon | Produce | no | Lemons |
| Lime | Produce | no | Limes |
| Parsley | Produce | no | Fresh parsley, Flat-leaf parsley, Italian parsley |
| Cilantro | Produce | no | Coriander leaves, Fresh coriander, Cilantro leaves |
| Basil | Produce | no | Fresh basil, Basil leaves |
| Fresh oregano | Produce | no | Oregano leaves |
| Fresh thyme | Produce | no | Thyme sprigs |
| Fresh rosemary | Produce | no | Rosemary sprigs |
| Mint | Produce | no | Fresh mint, Mint leaves |
| Dill | Produce | no | Fresh dill |

## Meat and seafood

| Name | Store section | Pantry basic | Other names (not these) |
|---|---|---|---|
| Ground beef | Meat | no | Minced beef, Beef mince, Mince, Hamburger meat |
| Ground pork | Meat | no | Minced pork, Pork mince |
| Ground turkey | Meat | no | Turkey mince, Minced turkey |
| Chicken breasts | Meat | no | Chicken breast, Boneless skinless chicken breasts, Chicken breast fillets |
| Chicken thighs | Meat | no | Chicken thigh, Boneless skinless chicken thighs, Chicken thigh fillets |
| Chicken drumsticks | Meat | no | Drumsticks |
| Whole chicken | Meat | no | Roasting chicken |
| Flank steak | Meat | no | Bavette |
| Stewing beef | Meat | no | Beef stew meat, Braising steak, Chuck steak, Stewing steak |
| Pork shoulder | Meat | no | Pork butt, Boston butt |
| Pork chops | Meat | no | Pork chop |
| Bacon | Meat | no | Streaky bacon, Bacon rashers, Bacon strips |
| Italian sausage | Meat | no | Sausage meat |
| Salmon fillets | Seafood | no | Salmon, Salmon fillet |
| Shrimp | Seafood | no | Prawns, King prawns |
| White fish fillets | Seafood | no | Cod fillets, White fish |

## Dairy and eggs

| Name | Store section | Pantry basic | Other names (not these) |
|---|---|---|---|
| Eggs | Dairy | no | Egg, Large eggs |
| Butter | Dairy | yes | Unsalted butter, Salted butter |
| Milk | Dairy | no | Whole milk, Skim milk, Semi-skimmed milk, 2% milk |
| Heavy cream | Dairy | no | Double cream, Whipping cream, Heavy whipping cream |
| Half-and-half | Dairy | no | Half and half, Half & half, Single cream |
| Sour cream | Dairy | no | Soured cream |
| Greek yogurt | Dairy | no | Plain Greek yogurt, Low-fat Greek yogurt, Greek yoghurt, Strained yogurt |
| Plain yogurt | Dairy | no | Natural yogurt, Natural yoghurt |
| Cream cheese | Dairy | no | Soft cheese |
| Cheddar | Dairy | no | Cheddar cheese, Shredded cheddar, Grated cheddar |
| Mozzarella | Dairy | no | Mozzarella cheese, Shredded mozzarella |
| Parmesan | Dairy | no | Parmigiano Reggiano, Parmigiano-Reggiano, Parmesan cheese, Grated parmesan |
| Pecorino Romano | Dairy | no | Pecorino |
| Feta | Dairy | no | Feta cheese |

## Bakery and frozen

| Name | Store section | Pantry basic | Other names (not these) |
|---|---|---|---|
| Tortillas | Bakery | no | Flour tortillas, Wraps, Tortilla wraps |
| Pitas | Bakery | no | Pita, Pita bread, Pitta bread, Pittas |
| Burger buns | Bakery | no | Hamburger buns, Brioche buns |
| Country bread | Bakery | no | Sourdough loaf, Rustic bread, Crusty bread, Country-style bread |
| Naan | Bakery | no | Naan bread |
| Frozen peas | Frozen | no | Peas, Garden peas |
| Frozen corn | Frozen | no | Sweetcorn, Corn kernels |

## Pantry: cans, jars, sauces, oils and spices

| Name | Store section | Pantry basic | Other names (not these) |
|---|---|---|---|
| Crushed tomatoes | Pantry | no | Chopped tomatoes, Tinned tomatoes, Canned crushed tomatoes |
| Diced tomatoes | Pantry | no | Canned diced tomatoes |
| Whole peeled tomatoes | Pantry | no | Plum tomatoes, San Marzano tomatoes, Whole tomatoes, Peeled tomatoes |
| Passata | Pantry | no | Tomato passata, Strained tomatoes |
| Tomato paste | Pantry | yes | Tomato purée, Tomato puree, Tomato concentrate |
| Coconut milk | Pantry | no | Canned coconut milk |
| Chickpeas | Pantry | no | Garbanzo beans, Canned chickpeas |
| Black beans | Pantry | no | Canned black beans |
| Kidney beans | Pantry | no | Red kidney beans, Canned kidney beans |
| Refried beans | Pantry | no | Canned refried beans |
| Chicken stock | Pantry | yes | Chicken broth, Chicken bouillon, Chicken stock cube |
| Beef stock | Pantry | yes | Beef broth, Beef bouillon, Beef stock cube |
| Vegetable stock | Pantry | yes | Vegetable broth, Vegetable bouillon, Veg stock |
| Olive oil | Pantry | yes | Extra-virgin olive oil, Extra virgin olive oil, EVOO |
| Vegetable oil | Pantry | yes | Canola oil, Rapeseed oil, Sunflower oil, Neutral oil |
| Sesame oil | Pantry | yes | Toasted sesame oil |
| Cooking spray | Pantry | yes | Nonstick spray, Pan spray, Oil spray |
| Soy sauce | Pantry | yes | Light soy sauce, Shoyu |
| Worcestershire sauce | Pantry | yes | Worcester sauce |
| Red wine vinegar | Pantry | yes | |
| Apple cider vinegar | Pantry | yes | Cider vinegar |
| Honey | Pantry | yes | |
| Dijon mustard | Pantry | yes | Dijon |
| Salt | Pantry | yes | Table salt, Sea salt, Fine salt |
| Kosher salt | Pantry | yes | Coarse salt, Diamond Crystal |
| Flaky sea salt | Pantry | yes | Maldon salt, Flaky salt, Sea salt flakes |
| Black pepper | Pantry | yes | Pepper, Ground black pepper, Freshly ground black pepper, Black peppercorns |
| Cumin | Pantry | yes | Ground cumin, Cumin powder |
| Cumin seeds | Pantry | yes | Whole cumin |
| Ground coriander | Pantry | yes | Coriander powder |
| Paprika | Pantry | yes | Sweet paprika |
| Smoked paprika | Pantry | yes | Pimentón |
| Chili powder | Pantry | yes | Chilli powder |
| Cayenne pepper | Pantry | yes | Cayenne, Cayenne powder, Ground cayenne |
| Red pepper flakes | Pantry | yes | Chili flakes, Chilli flakes, Crushed red pepper |
| Turmeric | Pantry | yes | Ground turmeric, Turmeric powder |
| Garam masala | Pantry | yes | |
| Fennel seeds | Pantry | yes | Fennel seed |
| Dried oregano | Pantry | yes | |
| Dried thyme | Pantry | yes | |
| Ground cinnamon | Pantry | yes | Cinnamon |
| Garlic powder | Pantry | yes | Granulated garlic |
| Taco seasoning | Pantry | yes | Taco spice mix |

## Dry goods

| Name | Store section | Pantry basic | Other names (not these) |
|---|---|---|---|
| Rice | Dry goods | yes | Long-grain rice, White rice |
| Jasmine rice | Dry goods | yes | Thai jasmine rice |
| Basmati rice | Dry goods | yes | |
| Pasta | Dry goods | yes | Dried pasta |
| Spaghetti | Dry goods | yes | Dried spaghetti |
| Egg noodles | Dry goods | yes | |
| All-purpose flour | Dry goods | yes | Plain flour, Flour, AP flour |
| Sugar | Dry goods | yes | Granulated sugar, White sugar, Caster sugar |
| Brown sugar | Dry goods | yes | Light brown sugar, Dark brown sugar, Soft brown sugar |
| Dried kidney beans | Dry goods | no | |
| Dried lentils | Dry goods | no | Lentils, Red lentils, Green lentils |
| Masa harina | Dry goods | yes | Masa flour |
| Breadcrumbs | Dry goods | yes | Panko, Panko breadcrumbs |
